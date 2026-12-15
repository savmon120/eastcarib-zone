<?php

declare(strict_types=1);

namespace Drupal\audit_fields\Plugin\AuditAnalyzer;

use Drupal\audit\Attribute\AuditAnalyzer;
use Drupal\audit\AuditAnalyzerBase;
use Drupal\Component\Utility\Html;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\Entity\Display\EntityFormDisplayInterface;
use Drupal\Core\Entity\Display\EntityViewDisplayInterface;
use Drupal\Core\Entity\EntityDisplayRepositoryInterface;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityTypeBundleInfoInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\field\FieldConfigInterface;
use Drupal\field\FieldStorageConfigInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Analyzes entity fields and view modes.
 */
#[AuditAnalyzer(
  id: 'fields',
  label: new TranslatableMarkup('Fields Audit'),
  description: new TranslatableMarkup('Analyzes entity types, bundles, fields, and display configurations.'),
  menu_title: new TranslatableMarkup('Fields'),
  output_directory: 'fields',
  weight: 2,
)]
class FieldsAnalyzer extends AuditAnalyzerBase {

  /**
   * Score weights for different factors.
   */
  protected const SCORE_WEIGHTS = [
    'unused_fields' => 30,
    'orphaned_storage' => 15,
    'field_visibility' => 15,
    'field_count' => 20,
    'missing_descriptions' => 7,
    'view_modes' => 8,
    'form_modes' => 5,
  ];

  /**
   * Entity types to exclude from analysis.
   */
  protected const EXCLUDED_ENTITY_TYPES = [
    'content_moderation_state',
    'crop',
    'file',
    'menu_link_content',
    'paragraphs_library_item',
    'path_alias',
    'redirect',
    'search_api_task',
    'shortcut',
    'simplenews_subscriber',
    'simplenews_subscriber_history',
    'smart_date_override',
    'smart_date_rule',
    'webform_submission',
  ];

  /**
   * Cached module configuration.
   */
  protected ?ImmutableConfig $moduleConfig = NULL;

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
   * The entity display repository service.
   *
   * @var \Drupal\Core\Entity\EntityDisplayRepositoryInterface
   */
  protected EntityDisplayRepositoryInterface $entityDisplayRepository;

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
    $instance->configFactory = $container->get('config.factory');
    return $instance;
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $config
   *   The plugin configuration.
   *
   * @return array<string, mixed>
   *   The configuration form array.
   */
  public function buildConfigurationForm(array $config): array {
    return [
      'max_fields_per_bundle' => [
        '#type' => 'number',
        '#title' => $this->t('Maximum fields per bundle'),
        '#description' => $this->t('Maximum recommended fields per bundle. Guidelines: Simple sites: 15-20 | Medium sites: 25-35 | Complex sites: 40-50'),
        '#default_value' => $config['max_fields_per_bundle'] ?? 30,
        '#min' => 5,
        '#max' => 100,
        '#required' => TRUE,
      ],
      'max_view_modes' => [
        '#type' => 'number',
        '#title' => $this->t('Maximum view modes per bundle'),
        '#description' => $this->t('Maximum active view modes per bundle. Guidelines: Simple sites: 2-3 | Medium sites: 4-6 | Component-based: 8-12'),
        '#default_value' => $config['max_view_modes'] ?? 5,
        '#min' => 1,
        '#max' => 20,
        '#required' => TRUE,
      ],
      'max_form_modes' => [
        '#type' => 'number',
        '#title' => $this->t('Maximum form modes per bundle'),
        '#description' => $this->t('Maximum active form modes per bundle. Most sites only need 1-2.'),
        '#default_value' => $config['max_form_modes'] ?? 2,
        '#min' => 1,
        '#max' => 10,
        '#required' => TRUE,
      ],
      'ignored_fields' => [
        '#type' => 'textarea',
        '#title' => $this->t('Fields allowed to be hidden'),
        '#description' => $this->t('Fields that are hidden in every view mode or form mode on purpose, because their values are read in preprocess functions or templates, rendered through Views, or kept as data, one per line as entity_type:bundle:field_name. Use * as the bundle for all bundles of an entity type (for example paragraph:*:field_anchor). They are listed as acknowledged information and do not affect the score.'),
        '#default_value' => $config['ignored_fields'] ?? '',
        '#rows' => 4,
      ],
    ];
  }

  /**
   * Gets the module configuration.
   */
  protected function getConfig(): ImmutableConfig {
    if ($this->moduleConfig === NULL) {
      $this->moduleConfig = $this->configFactory->get('audit_fields.settings');
    }
    return $this->moduleConfig;
  }

  /**
   * Checks whether a field is listed in ignored_fields.
   *
   * @param string $entityTypeId
   *   The entity type ID.
   * @param string $bundleId
   *   The bundle ID.
   * @param string $fieldName
   *   The field machine name.
   *
   * @return bool
   *   TRUE for entity_type:bundle:field_name or entity_type:*:field_name
   *   entries.
   */
  protected function isFieldAllowedHidden(string $entityTypeId, string $bundleId, string $fieldName): bool {
    $entries = $this->splitLines((string) ($this->getConfig()->get('ignored_fields') ?? ''));
    return in_array($entityTypeId . ':' . $bundleId . ':' . $fieldName, $entries, TRUE)
      || in_array($entityTypeId . ':*:' . $fieldName, $entries, TRUE);
  }

  /**
   * Gets configured limits and thresholds.
   *
   * Severity calculation:
   * - OK: count <= limit
   * - Warning: count > limit AND count <= error_threshold
   * - Error: count > error_threshold (limit * 1.2)
   *
   * @return array<string, mixed>
   *   The limits and thresholds array.
   */
  protected function getLimitsAndThresholds(): array {
    $max_fields = (int) ($this->getConfig()->get('max_fields_per_bundle') ?? 30);
    $max_view_modes = (int) ($this->getConfig()->get('max_view_modes') ?? 5);
    $max_form_modes = (int) ($this->getConfig()->get('max_form_modes') ?? 2);

    return [
      'limits' => [
        'fields' => $max_fields,
        'view_modes' => $max_view_modes,
        'form_modes' => $max_form_modes,
      ],
      // Error thresholds: limit * 1.2 (20% over limit triggers error).
      'error_thresholds' => [
        'fields' => (int) floor($max_fields * 1.2),
        'view_modes' => (int) floor($max_view_modes * 1.2),
        'form_modes' => (int) floor($max_form_modes * 1.2),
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
    // Gather all data once.
    $inventory = $this->buildCompleteInventory();
    $config = $this->getLimitsAndThresholds();

    // Build separate files for each section.
    $files = $this->buildSectionFiles($inventory, $config);

    // Config-entity quality checks (orphaned storages, missing descriptions).
    $orphaned_storage = $this->analyzeOrphanedStorage();
    $missing_descriptions = $this->analyzeMissingDescriptions();
    $files['orphaned_storage'] = $orphaned_storage;
    $files['missing_descriptions'] = $missing_descriptions;

    // Calculate scores.
    $scores = $this->calculateScores($inventory, $config);
    $orphaned_count = (int) ($orphaned_storage['summary']['warnings'] ?? 0);
    $scores['factors']['orphaned_storage'] = $this->buildFieldQualityFactor(
      'orphaned_storage',
      (string) $this->t('Orphaned Field Storages'),
      $orphaned_count,
      8,
      (string) $this->t('No orphaned field storages'),
      $this->plainText($this->formatPlural($orphaned_count, '1 field storage without any instance', '@count field storages without any instance'))
    );
    $missing_descriptions_count = (int) ($missing_descriptions['summary']['notices'] ?? 0);
    $scores['factors']['missing_descriptions'] = $this->buildFieldQualityFactor(
      'missing_descriptions',
      (string) $this->t('Field Descriptions'),
      $missing_descriptions_count,
      2,
      (string) $this->t('All fields have help text'),
      $this->plainText($this->formatPlural($missing_descriptions_count, '1 field without help text', '@count fields without help text'))
    );

    // Calculate stats for reference.
    $stats = $this->calculateStats($inventory, $config);

    return [
      '_files' => $files,
      'score' => $scores,
      'stats' => $stats,
      'config' => $config,
    ];
  }

  /**
   * Builds separate files for each section.
   *
   * @param array<string, mixed> $inventory
   *   The complete inventory data.
   * @param array<string, mixed> $config
   *   The limits and thresholds configuration.
   *
   * @return array<string, mixed>
   *   The section files array.
   */
  protected function buildSectionFiles(array $inventory, array $config): array {
    /** @var array<string, mixed> $limits */
    $limits = $config['limits'];
    /** @var array<string, mixed> $errorThresholds */
    $errorThresholds = $config['error_thresholds'];

    // Collect all issues by iterating bundles once.
    $collections = $this->collectAllBundleIssues($inventory, $limits, $errorThresholds);

    // Assemble result files from collected issues.
    return $this->assembleResultFiles($collections, $limits, $errorThresholds, $inventory);
  }

  /**
   * Collects all bundle-level issues from the inventory.
   *
   * @param array<string, mixed> $inventory
   *   The complete inventory data.
   * @param array<string, mixed> $limits
   *   The configured limits.
   * @param array<string, mixed> $errorThresholds
   *   The error thresholds.
   *
   * @return array<string, array<int, array<string, mixed>>>
   *   Collected issues keyed by category.
   */
  private function collectAllBundleIssues(array $inventory, array $limits, array $errorThresholds): array {
    $collections = [
      'unused_fields' => [],
      'visibility_issues' => [],
      'field_count_issues' => [],
      'view_mode_issues' => [],
      'form_mode_issues' => [],
    ];

    foreach ($inventory['entity_types'] as $entity_type_id => $entity_type_data) {
      foreach ($entity_type_data['bundles'] as $bundle_id => $bundle_data) {
        $bundleContext = [
          'entity_type_id' => $entity_type_id,
          'entity_type_label' => $entity_type_data['label'],
          'bundle_id' => $bundle_id,
          'bundle_label' => $bundle_data['label'],
          'bundle_full_label' => $entity_type_data['label'] . ':' . $bundle_data['label'],
        ];

        $this->collectFieldCountIssues($collections['field_count_issues'], $bundle_data, $bundleContext, $limits, $errorThresholds);
        $this->collectModeIssues($collections['view_mode_issues'], $bundle_data, $bundleContext, $limits, $errorThresholds, 'view_modes');
        $this->collectModeIssues($collections['form_mode_issues'], $bundle_data, $bundleContext, $limits, $errorThresholds, 'form_modes');
        $this->collectFieldVisibilityIssues($collections['unused_fields'], $collections['visibility_issues'], $bundle_data, $bundleContext);
      }
    }

    return $collections;
  }

  /**
   * Collects field count issues for a single bundle.
   *
   * @param array<int, array<string, mixed>> &$issues
   *   The issues array to append to.
   * @param array<string, mixed> $bundle_data
   *   The bundle data.
   * @param array<string, string> $context
   *   The bundle context with entity_type_id, labels, etc.
   * @param array<string, mixed> $limits
   *   The configured limits.
   * @param array<string, mixed> $errorThresholds
   *   The error thresholds.
   */
  private function collectFieldCountIssues(array &$issues, array $bundle_data, array $context, array $limits, array $errorThresholds): void {
    $fieldCount = $bundle_data['stats']['field_count'];

    if ($fieldCount <= $limits['fields']) {
      return;
    }

    $isCritical = $fieldCount > $errorThresholds['fields'];
    $issues[] = $this->createResultItem(
      $isCritical ? 'error' : 'warning',
      $isCritical ? 'FIELDS_CRITICAL' : 'FIELDS_OVER_LIMIT',
      $isCritical
        ? $this->t('Bundle "@bundle" has @count fields (limit: @max, critical: @critical).', [
          '@bundle' => $context['bundle_full_label'],
          '@count' => $fieldCount,
          '@max' => $limits['fields'],
          '@critical' => $errorThresholds['fields'],
        ])
        : $this->t('Bundle "@bundle" has @count fields (limit: @max).', [
          '@bundle' => $context['bundle_full_label'],
          '@count' => $fieldCount,
          '@max' => $limits['fields'],
        ]),
      [
        'entity_type' => $context['entity_type_id'],
        'entity_type_label' => $context['entity_type_label'],
        'bundle' => $context['bundle_id'],
        'bundle_label' => $context['bundle_label'],
        'field_count' => $fieldCount,
        'limit' => $limits['fields'],
        'error_threshold' => $errorThresholds['fields'],
        'severity_level' => $isCritical ? 'error' : 'warning',
      ]
    );
  }

  /**
   * Collects view mode or form mode issues for a single bundle.
   *
   * @param array<int, array<string, mixed>> &$issues
   *   The issues array to append to.
   * @param array<string, mixed> $bundle_data
   *   The bundle data.
   * @param array<string, string> $context
   *   The bundle context with entity_type_id, labels, etc.
   * @param array<string, mixed> $limits
   *   The configured limits.
   * @param array<string, mixed> $errorThresholds
   *   The error thresholds.
   * @param string $modeType
   *   Either 'view_modes' or 'form_modes'.
   */
  private function collectModeIssues(array &$issues, array $bundle_data, array $context, array $limits, array $errorThresholds, string $modeType): void {
    $modeCount = count($bundle_data[$modeType] ?? []);

    if ($modeCount <= $limits[$modeType]) {
      return;
    }

    $isCritical = $modeCount > $errorThresholds[$modeType];
    $modeLabels = $this->getModeTypeLabels($modeType);

    $issues[] = $this->createResultItem(
      $isCritical ? 'error' : 'warning',
      $modeLabels['code_prefix'] . ($isCritical ? '_CRITICAL' : '_OVER_LIMIT'),
      $this->buildModeIssueMessage($isCritical, $context, $modeCount, $modeLabels['label'], $limits[$modeType], $errorThresholds[$modeType]),
      [
        'entity_type' => $context['entity_type_id'],
        'entity_type_label' => $context['entity_type_label'],
        'bundle' => $context['bundle_id'],
        'bundle_label' => $context['bundle_label'],
        $modeLabels['count_key'] => $modeCount,
        'limit' => $limits[$modeType],
        'error_threshold' => $errorThresholds[$modeType],
        $modeType => array_keys($bundle_data[$modeType] ?? []),
        'severity_level' => $isCritical ? 'error' : 'warning',
      ]
    );
  }

  /**
   * Returns label configuration for a given mode type.
   *
   * @param string $modeType
   *   Either 'view_modes' or 'form_modes'.
   *
   * @return array{label: string, code_prefix: string, count_key: string}
   *   The label, code prefix, and count key for the mode type.
   */
  private function getModeTypeLabels(string $modeType): array {
    $isViewMode = $modeType === 'view_modes';
    return [
      'label' => $isViewMode ? 'view modes' : 'form modes',
      'code_prefix' => $isViewMode ? 'VIEW_MODES' : 'FORM_MODES',
      'count_key' => $isViewMode ? 'view_mode_count' : 'form_mode_count',
    ];
  }

  /**
   * Builds the translated message for a mode count issue.
   *
   * @param bool $isCritical
   *   Whether the issue is critical.
   * @param array<string, string> $context
   *   The bundle context.
   * @param int $modeCount
   *   The actual mode count.
   * @param string $modeLabel
   *   The human-readable mode label.
   * @param int $limit
   *   The configured limit.
   * @param int $criticalThreshold
   *   The critical threshold.
   *
   * @return string
   *   The translated message string.
   */
  private function buildModeIssueMessage(bool $isCritical, array $context, int $modeCount, string $modeLabel, int $limit, int $criticalThreshold): string {
    if ($isCritical) {
      return $this->plainText($this->t('Bundle "@bundle" has @count @mode_label (limit: @max, critical: @critical).', [
        '@bundle' => $context['bundle_full_label'],
        '@count' => $modeCount,
        '@mode_label' => $modeLabel,
        '@max' => $limit,
        '@critical' => $criticalThreshold,
      ]));
    }
    return $this->plainText($this->t('Bundle "@bundle" has @count @mode_label (limit: @max).', [
      '@bundle' => $context['bundle_full_label'],
      '@count' => $modeCount,
      '@mode_label' => $modeLabel,
      '@max' => $limit,
    ]));
  }

  /**
   * Collects field visibility and unused field issues for a single bundle.
   *
   * @param array<int, array<string, mixed>> &$unusedFields
   *   The unused fields array to append to.
   * @param array<int, array<string, mixed>> &$visibilityIssues
   *   The visibility issues array to append to.
   * @param array<string, mixed> $bundle_data
   *   The bundle data.
   * @param array<string, string> $context
   *   The bundle context with entity_type_id, labels, etc.
   */
  private function collectFieldVisibilityIssues(array &$unusedFields, array &$visibilityIssues, array $bundle_data, array $context): void {
    foreach ($bundle_data['fields'] as $field_name => $field_info) {
      $hiddenInView = $field_info['hidden_in_all_view_modes'] ?? FALSE;
      $hiddenInForm = $field_info['hidden_in_all_form_modes'] ?? FALSE;

      $baseDetails = [
        'entity_type' => $context['entity_type_id'],
        'entity_type_label' => $context['entity_type_label'],
        'bundle' => $context['bundle_id'],
        'bundle_label' => $context['bundle_label'],
        'field_name' => $field_name,
        'field_label' => $field_info['label'],
        'field_type' => $field_info['type'],
      ];
      $allowed = ($hiddenInView || $hiddenInForm)
        && $this->isFieldAllowedHidden($context['entity_type_id'], $context['bundle_id'], (string) $field_name);

      if ($hiddenInView && $hiddenInForm) {
        $item = $this->createResultItem(
          'warning',
          'FIELD_UNUSED',
          $this->t('Field "@field" in @bundle is not used in any display or form.', [
            '@field' => $field_info['label'],
            '@bundle' => $context['bundle_full_label'],
          ]),
          $baseDetails
        );
        $unusedFields[] = $allowed ? $this->acknowledgeHiddenField($item) : $item;
      }
      elseif ($hiddenInView) {
        $item = $this->createResultItem(
          'notice',
          'FIELD_NOT_DISPLAYED',
          $this->t('Field "@field" in @bundle is not displayed in any view mode.', [
            '@field' => $field_info['label'],
            '@bundle' => $context['bundle_full_label'],
          ]),
          $baseDetails + ['issue_type' => 'not_displayed']
        );
        $visibilityIssues[] = $allowed ? $this->acknowledgeHiddenField($item) : $item;
      }
      elseif ($hiddenInForm) {
        $item = $this->createResultItem(
          'notice',
          'FIELD_NOT_IN_FORM',
          $this->t('Field "@field" in @bundle is not in any form mode.', [
            '@field' => $field_info['label'],
            '@bundle' => $context['bundle_full_label'],
          ]),
          $baseDetails + ['issue_type' => 'not_in_form']
        );
        $visibilityIssues[] = $allowed ? $this->acknowledgeHiddenField($item) : $item;
      }
    }
  }

  /**
   * Acknowledges a hidden field listed in ignored_fields.
   *
   * @param array<string, mixed> $item
   *   The result item of the hidden field.
   *
   * @return array<string, mixed>
   *   The acknowledged result item.
   */
  private function acknowledgeHiddenField(array $item): array {
    return $this->acknowledgeResultItem($item, (string) $this->t('allowed to be hidden in the Fields audit settings'));
  }

  /**
   * Assembles result files from collected issues.
   *
   * @param array<string, array<int, array<string, mixed>>> $collections
   *   The collected issues keyed by category.
   * @param array<string, mixed> $limits
   *   The configured limits.
   * @param array<string, mixed> $errorThresholds
   *   The error thresholds.
   * @param array<string, mixed> $inventory
   *   The complete inventory data.
   *
   * @return array<string, mixed>
   *   The section files array.
   */
  private function assembleResultFiles(array $collections, array $limits, array $errorThresholds, array $inventory): array {
    /** @var array<string, mixed> $files */
    $files = [];

    // Build files.
    // Acknowledged items are informational and not counted.
    $unusedWarnings = count(array_filter($collections['unused_fields'], fn(array $item): bool => $item['severity'] !== 'info'));
    $files['unused_fields'] = $this->createResult($collections['unused_fields'], 0, $unusedWarnings, 0);
    $files['unused_fields']['count'] = $unusedWarnings;

    $visibilityNotices = count(array_filter($collections['visibility_issues'], fn(array $item): bool => $item['severity'] !== 'info'));
    $files['field_visibility'] = $this->createResult($collections['visibility_issues'], 0, 0, $visibilityNotices);
    $files['field_visibility']['count'] = $visibilityNotices;

    $files['field_count'] = $this->buildThresholdResultFile($collections['field_count_issues'], $limits, $errorThresholds);
    $files['view_modes'] = $this->buildThresholdResultFile($collections['view_mode_issues'], $limits, $errorThresholds);
    $files['form_modes'] = $this->buildThresholdResultFile($collections['form_mode_issues'], $limits, $errorThresholds);

    // Display architecture file (informational).
    $files['display_architecture'] = $this->createResult([], 0, 0, 0);
    $files['display_architecture']['architecture'] = $this->collectDisplayArchitecture($inventory);

    // Inventory file (informational).
    $files['inventory'] = $this->createResult([], 0, 0, 0);
    $files['inventory']['entity_types'] = $inventory['entity_types'];
    $files['inventory']['totals'] = $inventory['totals'];

    return $files;
  }

  /**
   * Builds a result file for threshold-based issues.
   *
   * @param array<int, array<string, mixed>> $issues
   *   The issues array.
   * @param array<string, mixed> $limits
   *   The configured limits.
   * @param array<string, mixed> $errorThresholds
   *   The error thresholds.
   *
   * @return array<string, mixed>
   *   The result file array with limits and error_thresholds.
   */
  private function buildThresholdResultFile(array $issues, array $limits, array $errorThresholds): array {
    $errors = count(array_filter($issues, fn($i) => $i['severity'] === 'error'));
    $warnings = count(array_filter($issues, fn($i) => $i['severity'] === 'warning'));
    $result = $this->createResult($issues, $errors, $warnings, 0);
    $result['limits'] = $limits;
    $result['error_thresholds'] = $errorThresholds;
    return $result;
  }

  /**
   * {@inheritdoc}
   *
   * @return array<string, mixed>
   *   The audit checks configuration.
   */
  public function getAuditChecks(): array {
    return [
      'unused_fields' => [
        'label' => $this->t('Unused Fields'),
        'description' => $this->t('Fields not used in any display mode or form mode. These consume database space and add complexity.'),
        'affects_score' => TRUE,
        'weight' => self::SCORE_WEIGHTS['unused_fields'],
        'file_key' => 'unused_fields',
        'score_factor_key' => 'unused_fields',
      ],
      'orphaned_storage' => [
        'label' => $this->t('Orphaned Field Storages'),
        'description' => $this->t('Field storage definitions that have no field instance on any bundle. They linger in the database and config without being usable.'),
        'file_types' => ['config'],
        'affects_score' => TRUE,
        'weight' => self::SCORE_WEIGHTS['orphaned_storage'],
        'file_key' => 'orphaned_storage',
        'score_factor_key' => 'orphaned_storage',
      ],
      'missing_descriptions' => [
        'label' => $this->t('Missing Field Descriptions'),
        'description' => $this->t('Configurable fields without help text. A description helps content editors understand what to enter.'),
        'file_types' => ['config'],
        'affects_score' => TRUE,
        'weight' => self::SCORE_WEIGHTS['missing_descriptions'],
        'file_key' => 'missing_descriptions',
        'score_factor_key' => 'missing_descriptions',
      ],
      'field_visibility' => [
        'label' => $this->t('Field Visibility'),
        'description' => $this->t('Fields with partial visibility (only in forms or only in displays).'),
        'affects_score' => TRUE,
        'weight' => self::SCORE_WEIGHTS['field_visibility'],
        'file_key' => 'field_visibility',
        'score_factor_key' => 'field_visibility',
      ],
      'field_count' => [
        'label' => $this->t('Field Count'),
        'description' => $this->t('Bundles with excessive fields increase complexity and maintenance effort.'),
        'affects_score' => TRUE,
        'weight' => self::SCORE_WEIGHTS['field_count'],
        'file_key' => 'field_count',
        'score_factor_key' => 'field_count',
      ],
      'view_modes' => [
        'label' => $this->t('View Modes'),
        'description' => $this->t('Bundles with excessive view modes increase maintenance overhead.'),
        'affects_score' => TRUE,
        'weight' => self::SCORE_WEIGHTS['view_modes'],
        'file_key' => 'view_modes',
        'score_factor_key' => 'view_modes',
      ],
      'form_modes' => [
        'label' => $this->t('Form Modes'),
        'description' => $this->t('Bundles with excessive form modes. Most sites only need 1-2.'),
        'affects_score' => TRUE,
        'weight' => self::SCORE_WEIGHTS['form_modes'],
        'file_key' => 'form_modes',
        'score_factor_key' => 'form_modes',
      ],
      'display_architecture' => [
        'label' => $this->t('Display Architecture'),
        'description' => $this->t('Shows formatter configuration for each field in each view mode.'),
        'affects_score' => FALSE,
        'weight' => 0,
        'file_key' => 'display_architecture',
        'score_factor_key' => NULL,
      ],
      'inventory' => [
        'label' => $this->t('Field Inventory'),
        'description' => $this->t('Overview of entity types, bundles, and field counts. Informational only.'),
        'affects_score' => FALSE,
        'weight' => 0,
        'file_key' => 'inventory',
        'score_factor_key' => NULL,
      ],
    ];
  }

  /**
   * {@inheritdoc}
   *
   * @param string $check_id
   *   The check identifier.
   * @param array<string, mixed> $data
   *   The check data including _files.
   *
   * @return array<string, mixed>
   *   The check content render array.
   */
  public function buildCheckContent(string $check_id, array $data): array {
    $files = $data['_files'] ?? [];

    return match ($check_id) {
      'unused_fields' => $this->buildUnusedFieldsContent($files),
      'orphaned_storage' => $this->buildOrphanedStorageContent($files),
      'missing_descriptions' => $this->buildMissingDescriptionsContent($files),
      'field_visibility' => $this->buildFieldVisibilityContent($files),
      'field_count' => $this->buildFieldCountContent($files),
      'view_modes' => $this->buildViewModesContent($files),
      'form_modes' => $this->buildFormModesContent($files),
      'display_architecture' => $this->buildDisplayArchitectureContent($files),
      'inventory' => $this->buildInventoryContent($files),
      default => [],
    };
  }

  /**
   * Returns custom filter configuration for fields audit.
   *
   * @return array<string, mixed>
   *   The filter configuration array.
   */
  protected function getFieldsCustomFilters(): array {
    return [
      'entity-type' => [
        'label' => (string) $this->t('Entity Type'),
        'attribute' => 'data-entity-type',
        'styled' => TRUE,
      ],
      'bundle' => [
        'label' => (string) $this->t('Bundle'),
        'attribute' => 'data-bundle',
        'styled' => TRUE,
      ],
      'field-type' => [
        'label' => (string) $this->t('Field Type'),
        'attribute' => 'data-field-type',
        'styled' => TRUE,
      ],
    ];
  }

  /**
   * Builds the unused fields section content.
   *
   * @param array<string, mixed> $files
   *   The section files data.
   *
   * @return array<string, mixed>
   *   The content render array.
   */
  protected function buildUnusedFieldsContent(array $files): array {
    $unusedData = $files['unused_fields'] ?? [];

    return $this->ui->buildIssueListFromResults(
      $unusedData['results'] ?? [],
      (string) $this->t('All fields are used in at least one display mode or form mode.'),
      function (array $item, $ui): array {
        return $this->buildUnusedFieldIssueItem($item);
      },
      $this->getFieldsCustomFilters()
    );
  }

  /**
   * Builds a single unused field issue item for the faceted list.
   *
   * @param array<string, mixed> $item
   *   The result item from the unused fields analysis.
   *
   * @return array<string, mixed>
   *   The formatted issue item array for the faceted list.
   */
  private function buildUnusedFieldIssueItem(array $item): array {
    $details = $item['details'] ?? [];
    $fieldName = $details['field_name'] ?? '';
    $entityType = $details['entity_type'] ?? '';
    $bundle = $details['bundle'] ?? '';

    return [
      'severity' => ($item['severity'] ?? 'warning') === 'info' ? NULL : 'warning',
      'code' => 'UNUSED',
      'file' => $fieldName,
      'label' => (string) $this->t('Unused field'),
      'description' => $this->buildUnusedFieldDescription($details),
      'tags' => ['cleanup', 'maintenance'],
      'custom_data' => [
        'entity-type' => $entityType,
        'bundle' => $bundle,
        'field-type' => $details['field_type'] ?? '',
      ],
    ];
  }

  /**
   * Builds the explanation for an unused field issue.
   *
   * @param array<string, mixed> $details
   *   The item details array.
   *
   * @return array<string, mixed>
   *   The explanation render array.
   */
  private function buildUnusedFieldDescription(array $details): array {
    return $this->ui->explanation(array_merge([
      'details' => [
        (string) $this->t('Entity type:') => $this->labelWithId($details['entity_type_label'] ?? '', $details['entity_type'] ?? ''),
        (string) $this->t('Bundle:') => $this->labelWithId($details['bundle_label'] ?? '', $details['bundle'] ?? ''),
        (string) $this->t('Field:') => $this->labelWithId($details['field_label'] ?? '', $details['field_name'] ?? ''),
        (string) $this->t('Field type:') => (string) ($details['field_type'] ?? ''),
      ],
    ], $this->getUnusedFieldFixParts()));
  }

  /**
   * Formats a label followed by its machine name, as "Label (id)".
   *
   * @param mixed $label
   *   The human-readable label.
   * @param mixed $id
   *   The machine name.
   *
   * @return string
   *   Plain text, escaped when rendered.
   */
  private function labelWithId(mixed $label, mixed $id): string {
    return (string) $label . ' (' . (string) $id . ')';
  }

  /**
   * Returns the fix instructions for unused field issues.
   *
   * @return array<int|string, mixed>
   *   Explanation parts.
   */
  private function getUnusedFieldFixParts(): array {
    return [
      'problem' => $this->t('This field is not configured in any view mode or form mode. It consumes database space and adds complexity without providing value.'),
      [
        'label' => $this->t('Solutions:'),
        'details' => [
          [
            'label' => $this->t('Delete field:'),
            'value' => $this->t('If the field contains no data or the data is no longer needed, delete the field configuration.'),
          ],
          [
            'label' => $this->t('Configure display:'),
            'value' => $this->t('If the field should be visible, configure it in the appropriate view modes.'),
          ],
          [
            'label' => $this->t('Configure form:'),
            'value' => $this->t('If the field should be editable, configure it in the appropriate form modes.'),
          ],
          [
            'label' => $this->t('Programmatic use:'),
            'value' => $this->t('If the field is used programmatically (in code, Views, etc.), document this and consider adding it to at least one display for reference.'),
          ],
        ],
      ],
    ];
  }

  /**
   * Builds the field visibility section content.
   *
   * @param array<string, mixed> $files
   *   The section files data.
   *
   * @return array<string, mixed>
   *   The content render array.
   */
  protected function buildFieldVisibilityContent(array $files): array {
    $visibilityData = $files['field_visibility'] ?? [];

    return $this->ui->buildIssueListFromResults(
      $visibilityData['results'] ?? [],
      (string) $this->t(
        'All fields are visible in both display modes and form modes.'
      ),
      function (array $item, $ui): array {
        return $this->buildVisibilityIssueItem($item);
      },
      $this->getFieldsCustomFilters()
    );
  }

  /**
   * Processes a single visibility issue item for the faceted list.
   *
   * @param array<string, mixed> $item
   *   The result item from the visibility analysis.
   *
   * @return array<string, mixed>
   *   The formatted issue item array for the faceted list.
   */
  private function buildVisibilityIssueItem(
    array $item,
  ): array {
    $fields = $this->extractFieldDetails($item['details'] ?? []);
    $issueType = $fields['issue_type'];

    $description = $this->buildVisibilityDescription(
      $fields['entity_type_label'],
      $fields['entity_type'],
      $fields['bundle_label'],
      $fields['bundle'],
      $fields['field_label'],
      $fields['field_name'],
      $fields['field_type'],
      $this->getVisibilityIssueTypeLabel($issueType)
    );

    return [
      'severity' => ($item['severity'] ?? 'notice') === 'info' ? NULL : 'notice',
      'code' => 'VISIBILITY',
      'file' => $fields['field_name'],
      'label' => $this->getVisibilitySimpleLabel($issueType),
      'description' => $description,
      'tags' => ['configuration'],
      'custom_data' => [
        'entity-type' => $fields['entity_type'],
        'bundle' => $fields['bundle'],
        'field-type' => $fields['field_type'],
      ],
    ];
  }

  /**
   * Extracts and normalizes field details from a result item.
   *
   * @param array<string, mixed> $details
   *   The raw details array from a result item.
   *
   * @return array{field_name: string, field_label: string, field_type: string, entity_type: string, entity_type_label: string, bundle: string, bundle_label: string, issue_type: string}
   *   The normalized field details with defaults applied.
   */
  private function extractFieldDetails(array $details): array {
    return [
      'field_name' => $details['field_name'] ?? '',
      'field_label' => $details['field_label'] ?? '',
      'field_type' => $details['field_type'] ?? '',
      'entity_type' => $details['entity_type'] ?? '',
      'entity_type_label' => $details['entity_type_label'] ?? '',
      'bundle' => $details['bundle'] ?? '',
      'bundle_label' => $details['bundle_label'] ?? '',
      'issue_type' => $details['issue_type'] ?? 'unknown',
    ];
  }

  /**
   * Builds the explanation for a visibility issue.
   *
   * @param string $entityTypeLabel
   *   The entity type human-readable label.
   * @param string $entityType
   *   The entity type machine name.
   * @param string $bundleLabel
   *   The bundle human-readable label.
   * @param string $bundle
   *   The bundle machine name.
   * @param string $fieldLabel
   *   The field human-readable label.
   * @param string $fieldName
   *   The field machine name.
   * @param string $fieldType
   *   The field type machine name.
   * @param string $issueTypeLabel
   *   The translated issue type label.
   *
   * @return array<string, mixed>
   *   The explanation render array.
   */
  private function buildVisibilityDescription(
    string $entityTypeLabel,
    string $entityType,
    string $bundleLabel,
    string $bundle,
    string $fieldLabel,
    string $fieldName,
    string $fieldType,
    string $issueTypeLabel,
  ): array {
    return $this->ui->explanation(array_merge([
      'details' => [
        (string) $this->t('Entity type:') => $this->labelWithId($entityTypeLabel, $entityType),
        (string) $this->t('Bundle:') => $this->labelWithId($bundleLabel, $bundle),
        (string) $this->t('Field:') => $this->labelWithId($fieldLabel, $fieldName),
        (string) $this->t('Field type:') => $fieldType,
        (string) $this->t('Issue:') => $issueTypeLabel,
      ],
    ], $this->getVisibilityFixParts()));
  }

  /**
   * Returns the translated label for a visibility issue type.
   *
   * @param string $issueType
   *   The issue type: 'not_displayed' or 'not_in_form'.
   *
   * @return string
   *   The translated issue type label.
   */
  private function getVisibilityIssueTypeLabel(
    string $issueType,
  ): string {
    return $issueType === 'not_displayed'
      ? (string) $this->t('Not in any display mode')
      : (string) $this->t('Not in any form mode');
  }

  /**
   * Returns the simplified label for a visibility issue type.
   *
   * Used for the Issue Type filter in the faceted list.
   *
   * @param string $issueType
   *   The issue type: 'not_displayed' or 'not_in_form'.
   *
   * @return string
   *   The simplified translated label.
   */
  private function getVisibilitySimpleLabel(
    string $issueType,
  ): string {
    return $issueType === 'not_displayed'
      ? (string) $this->t('Not displayed')
      : (string) $this->t('Not in form');
  }

  /**
   * Returns the fix instructions for visibility issues.
   *
   * @return array<int|string, mixed>
   *   Explanation parts with common scenarios and recommendations.
   */
  private function getVisibilityFixParts(): array {
    return [
      'note' => $this->t('This field has partial visibility, which may be intentional.'),
      [
        'label' => $this->t('Common scenarios:'),
        'details' => [
          [
            'label' => $this->t('Only in form:'),
            'value' => $this->t('Field is editable but displayed via custom code or Views.'),
          ],
          [
            'label' => $this->t('Only in display:'),
            'value' => $this->t('Field is computed, auto-populated, or edited via other means (API, migrations).'),
          ],
        ],
      ],
      'recommendation' => $this->t('Review if this configuration is intentional. If the field should be visible/editable, configure it appropriately.'),
    ];
  }

  /**
   * Returns custom filter configuration for bundle-level audit sections.
   *
   * @return array<string, mixed>
   *   The filter configuration array.
   */
  protected function getBundleCustomFilters(): array {
    return [
      'entity-type' => [
        'label' => (string) $this->t('Entity Type'),
        'attribute' => 'data-entity-type',
        'styled' => TRUE,
      ],
      'bundle' => [
        'label' => (string) $this->t('Bundle'),
        'attribute' => 'data-bundle',
        'styled' => TRUE,
      ],
    ];
  }

  /**
   * Builds the field count section content.
   *
   * @param array<string, mixed> $files
   *   The section files data.
   *
   * @return array<string, mixed>
   *   The content render array.
   */
  protected function buildFieldCountContent(array $files): array {
    $fieldCountData = $files['field_count'] ?? [];
    $limits = $fieldCountData['limits'] ?? [];

    $fix_parts = [
      'problem' => $this->t('Bundles with too many fields become difficult to maintain, slow down entity operations, and increase page load times.'),
      [
        'label' => $this->t('Solutions:'),
        'details' => [
          [
            'label' => $this->t('Remove unused fields:'),
            'value' => $this->t('Delete fields that are no longer needed.'),
          ],
          [
            'label' => $this->t('Use Paragraphs:'),
            'value' => $this->t('Group related fields into Paragraph types for better organization.'),
          ],
          [
            'label' => $this->t('Split content type:'),
            'value' => $this->t('Consider creating separate content types for different use cases.'),
          ],
          [
            'label' => $this->t('Use references:'),
            'value' => $this->t('Move complex data to separate entities and reference them.'),
          ],
        ],
      ],
    ];

    return $this->buildThresholdIssueContent(
      $fieldCountData,
      (string) $this->t('All bundles have reasonable field counts (limit: @max).', [
        '@max' => $limits['fields'] ?? 30,
      ]),
      $fix_parts,
      'FIELD_COUNT',
      ['complexity', 'performance'],
      $this->buildFieldCountDetailItems(...)
    );
  }

  /**
   * Builds detail items specific to field count issues.
   *
   * @param array<string, mixed> $details
   *   The issue details.
   *
   * @return array<string, string>
   *   Additional detail list items as key-value pairs.
   */
  private function buildFieldCountDetailItems(array $details): array {
    $fieldCount = $details['field_count'] ?? 0;
    $limit = $details['limit'] ?? 30;
    $errorThreshold = $details['error_threshold'] ?? (int) floor($limit * 1.2);
    $severityLevel = $details['severity_level'] ?? 'warning';

    $statusText = $severityLevel === 'error'
      ? $this->plainText($this->t('Critical (exceeds @threshold)', ['@threshold' => $errorThreshold]))
      : (string) $this->t('Over limit');

    return [
      (string) $this->t('Field count:') => (string) $fieldCount,
      (string) $this->t('Limit:') => (string) $limit,
      (string) $this->t('Critical threshold:') => (string) $errorThreshold,
      (string) $this->t('Status:') => $statusText,
    ];
  }

  /**
   * Builds the view modes section content.
   *
   * @param array<string, mixed> $files
   *   The section files data.
   *
   * @return array<string, mixed>
   *   The content render array.
   */
  protected function buildViewModesContent(array $files): array {
    $viewModesData = $files['view_modes'] ?? [];
    $limits = $viewModesData['limits'] ?? [];

    $fix_parts = [
      'problem' => $this->t('Too many view modes increase maintenance overhead. Each view mode needs field configuration.'),
      [
        'label' => $this->t('Solutions:'),
        'details' => [
          [
            'label' => $this->t('Consolidate view modes:'),
            'value' => $this->t('Merge similar view modes that have minor differences.'),
          ],
          [
            'label' => $this->t('Use CSS:'),
            'value' => $this->t('Use CSS variations instead of separate view modes for styling differences.'),
          ],
          [
            'label' => $this->t('Review usage:'),
            'value' => $this->t('Check if all view modes are actually used in the site.'),
          ],
          [
            'label' => $this->t('Disable unused:'),
            'value' => $this->t('Disable view modes that are not actively used.'),
          ],
        ],
      ],
    ];

    return $this->buildThresholdIssueContent(
      $viewModesData,
      (string) $this->t('All bundles have reasonable view mode counts (limit: @max).', [
        '@max' => $limits['view_modes'] ?? 5,
      ]),
      $fix_parts,
      'VIEW_MODES',
      ['complexity', 'maintenance'],
      fn(array $details): array => $this->buildModeDetailItems($details, 'view_mode_count', 'view_modes')
    );
  }

  /**
   * Builds the form modes section content.
   *
   * @param array<string, mixed> $files
   *   The section files data.
   *
   * @return array<string, mixed>
   *   The content render array.
   */
  protected function buildFormModesContent(array $files): array {
    $formModesData = $files['form_modes'] ?? [];
    $limits = $formModesData['limits'] ?? [];

    $fix_parts = [
      'problem' => $this->t('Most sites only need 1-2 form modes. Excessive form modes add complexity.'),
      [
        'label' => $this->t('Solutions:'),
        'details' => [
          [
            'label' => $this->t('Review necessity:'),
            'value' => $this->t('Check if each form mode is actually needed.'),
          ],
          [
            'label' => $this->t('Use field permissions:'),
            'value' => $this->t('Use field-level permissions instead of separate form modes for access control.'),
          ],
          [
            'label' => $this->t('Consolidate:'),
            'value' => $this->t('Merge form modes with minor differences.'),
          ],
        ],
      ],
    ];

    return $this->buildThresholdIssueContent(
      $formModesData,
      (string) $this->t('All bundles have reasonable form mode counts (limit: @max).', [
        '@max' => $limits['form_modes'] ?? 2,
      ]),
      $fix_parts,
      'FORM_MODES',
      ['complexity', 'maintenance'],
      fn(array $details): array => $this->buildModeDetailItems($details, 'form_mode_count', 'form_modes')
    );
  }

  /**
   * Builds threshold-based issue content using the common pattern.
   *
   * Shared by buildFieldCountContent, buildViewModesContent,
   * and buildFormModesContent which all follow the same structure.
   *
   * @param array<string, mixed> $sectionData
   *   The section data containing results and limits.
   * @param string $successMessage
   *   The message to display when there are no issues.
   * @param array<int|string, mixed> $fixParts
   *   The explanation parts with fix instructions.
   * @param string $code
   *   The issue code (e.g., 'FIELD_COUNT', 'VIEW_MODES').
   * @param array<string> $tags
   *   The tags for the issue items.
   * @param callable $detailItemsCallback
   *   Callback that receives details array and returns additional
   *   detail items as key-value pairs.
   *
   * @return array<string, mixed>
   *   The content render array.
   */
  private function buildThresholdIssueContent(array $sectionData, string $successMessage, array $fixParts, string $code, array $tags, callable $detailItemsCallback): array {
    return $this->ui->buildIssueListFromResults(
      $sectionData['results'] ?? [],
      $successMessage,
      function (array $item, $ui) use ($fixParts, $code, $tags, $detailItemsCallback): array {
        return $this->buildThresholdIssueItem($item, $fixParts, $code, $tags, $detailItemsCallback);
      },
      $this->getBundleCustomFilters()
    );
  }

  /**
   * Builds a single threshold issue item for the faceted list.
   *
   * @param array<string, mixed> $item
   *   The result item from the threshold analysis.
   * @param array<int|string, mixed> $fixParts
   *   The explanation parts with fix instructions.
   * @param string $code
   *   The issue code.
   * @param array<string> $tags
   *   The tags for the issue.
   * @param callable $detailItemsCallback
   *   Callback to generate additional detail items.
   *
   * @return array<string, mixed>
   *   The formatted issue item array for the faceted list.
   */
  private function buildThresholdIssueItem(array $item, array $fixParts, string $code, array $tags, callable $detailItemsCallback): array {
    $details = $item['details'] ?? [];
    $entityType = $details['entity_type'] ?? '';
    $bundle = $details['bundle'] ?? '';
    $severityLevel = $details['severity_level'] ?? 'warning';

    $simpleLabel = $severityLevel === 'error'
      ? (string) $this->t('Critical')
      : (string) $this->t('Over limit');

    $description = $this->buildThresholdDescription(
      $details['entity_type_label'] ?? '',
      $entityType,
      $details['bundle_label'] ?? '',
      $bundle,
      $detailItemsCallback($details),
      $fixParts
    );

    return [
      'severity' => $item['severity'] ?? 'warning',
      'code' => $code,
      'file' => $entityType . ':' . $bundle,
      'label' => $simpleLabel,
      'description' => $description,
      'tags' => $tags,
      'custom_data' => [
        'entity-type' => $entityType,
        'bundle' => $bundle,
      ],
    ];
  }

  /**
   * Builds the explanation for a threshold-based issue item.
   *
   * @param string $entityTypeLabel
   *   The entity type label.
   * @param string $entityType
   *   The entity type ID.
   * @param string $bundleLabel
   *   The bundle label.
   * @param string $bundle
   *   The bundle ID.
   * @param array<string, string> $additionalItems
   *   Additional detail items, keyed by their translated label.
   * @param array<int|string, mixed> $fixParts
   *   The explanation parts with fix instructions.
   *
   * @return array<string, mixed>
   *   The explanation render array.
   */
  private function buildThresholdDescription(string $entityTypeLabel, string $entityType, string $bundleLabel, string $bundle, array $additionalItems, array $fixParts): array {
    $details = [
      (string) $this->t('Entity type:') => $this->labelWithId($entityTypeLabel, $entityType),
      (string) $this->t('Bundle:') => $this->labelWithId($bundleLabel, $bundle),
    ] + $additionalItems;

    return $this->ui->explanation(array_merge(['details' => $details], $fixParts));
  }

  /**
   * Builds detail items for mode-based issues (view modes or form modes).
   *
   * @param array<string, mixed> $details
   *   The issue details.
   * @param string $countKey
   *   The key for the mode count (e.g., 'view_mode_count').
   * @param string $modesKey
   *   The key for the modes list (e.g., 'view_modes').
   *
   * @return array<string, string>
   *   Additional detail list items as key-value pairs.
   */
  private function buildModeDetailItems(array $details, string $countKey, string $modesKey): array {
    $modeCount = $details[$countKey] ?? 0;
    $limit = $details['limit'] ?? 5;
    $errorThreshold = $details['error_threshold'] ?? (int) floor($limit * 1.2);
    $modes = $details[$modesKey] ?? [];

    $modeLabel = $modesKey === 'view_modes'
      ? (string) $this->t('View mode count:')
      : (string) $this->t('Form mode count:');

    $modesListLabel = $modesKey === 'view_modes'
      ? (string) $this->t('View modes:')
      : (string) $this->t('Form modes:');

    return [
      $modeLabel => (string) $modeCount,
      (string) $this->t('Limit:') => (string) $limit,
      (string) $this->t('Critical threshold:') => (string) $errorThreshold,
      $modesListLabel => implode(', ', $modes),
    ];
  }

  /**
   * Collects display architecture data for all bundles.
   *
   * @param array<string, mixed> $inventory
   *   The complete inventory data.
   *
   * @return array<string, mixed>
   *   Display architecture data keyed by entity type and bundle.
   */
  protected function collectDisplayArchitecture(array $inventory): array {
    $architecture = [];

    foreach ($inventory['entity_types'] as $entityTypeId => $entityTypeData) {
      foreach ($entityTypeData['bundles'] as $bundleId => $bundleData) {
        $bundleArchitecture = $this->collectBundleDisplayArchitecture($entityTypeId, $bundleId, $bundleData);
        if (!empty($bundleArchitecture)) {
          $architecture[$entityTypeId][$bundleId] = $bundleArchitecture;
        }
      }
    }

    return $architecture;
  }

  /**
   * Collects display architecture data for a single bundle.
   *
   * @param string $entityTypeId
   *   The entity type ID.
   * @param string $bundleId
   *   The bundle ID.
   * @param array<string, mixed> $bundleData
   *   The bundle data including view_modes and fields.
   *
   * @return array<string, mixed>
   *   The bundle architecture data, or empty array if not applicable.
   */
  private function collectBundleDisplayArchitecture(string $entityTypeId, string $bundleId, array $bundleData): array {
    $viewModes = $bundleData['view_modes'] ?? [];
    $fields = $bundleData['fields'] ?? [];

    if (empty($viewModes) || empty($fields)) {
      return [];
    }

    /** @var array<string, mixed> $fields */
    $fieldNames = array_keys($fields);
    /** @var list<string> $fieldNames */
    $viewDisplays = [];

    foreach (array_keys($viewModes) as $displayMode) {
      $displayMode = (string) $displayMode;
      $display = $this->loadViewDisplay($entityTypeId, $bundleId, $displayMode);
      if (!$display) {
        continue;
      }

      $viewDisplays[$displayMode] = $this->collectDisplayModeFields($display, $fieldNames);
    }

    if (empty($viewDisplays)) {
      return [];
    }

    return [
      'label' => $bundleData['label'] ?? $bundleId,
      'view_displays' => $viewDisplays,
    ];
  }

  /**
   * Collects field configuration for a single display mode.
   *
   * @param \Drupal\Core\Entity\Display\EntityViewDisplayInterface $display
   *   The view display entity.
   * @param array<string> $fieldNames
   *   The field names to check.
   *
   * @return array<string, array<string, mixed>>
   *   Field configuration data keyed by field name.
   */
  private function collectDisplayModeFields(EntityViewDisplayInterface $display, array $fieldNames): array {
    $components = $display->getComponents();
    $fieldConfigs = [];

    foreach ($fieldNames as $fieldName) {
      if (isset($components[$fieldName])) {
        $component = $components[$fieldName];
        $fieldConfigs[$fieldName] = [
          'formatter' => $component['type'] ?? 'unknown',
          'weight' => $component['weight'] ?? 0,
          'label' => $component['label'] ?? 'hidden',
        ];
      }
      else {
        $fieldConfigs[$fieldName] = [
          'formatter' => 'hidden',
          'weight' => NULL,
          'label' => 'hidden',
        ];
      }
    }

    return $fieldConfigs;
  }

  /**
   * Builds the display architecture content (informational).
   *
   * @param array<string, mixed> $files
   *   The section files data.
   *
   * @return array<string, mixed>
   *   The content render array.
   */
  protected function buildDisplayArchitectureContent(array $files): array {
    $sectionData = $files['display_architecture'] ?? [];
    $architecture = $sectionData['architecture'] ?? [];

    if (empty($architecture)) {
      return [
        '#type' => 'container',
        'info' => [
          '#type' => 'html_tag',
          '#tag' => 'p',
          '#attributes' => ['class' => ['audit-info-text']],
          '#value' => '<em>' . $this->t('This section is informational only and does not affect the audit score.') . '</em>',
        ],
        'message' => $this->ui->message(
          (string) $this->t('No display architecture data available.'),
          'info'
        ),
      ];
    }

    $build = [
      '#type' => 'container',
      'info' => [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#attributes' => ['class' => ['audit-info-text']],
        '#value' => '<em>' . $this->t('This section is informational only and does not affect the audit score. It shows which formatter is used for each field in each view mode.') . '</em>',
      ],
    ];

    foreach ($architecture as $entityTypeId => $bundles) {
      foreach ($bundles as $bundleId => $bundleData) {
        $section = $this->buildBundleArchitectureSection($entityTypeId, $bundleId, $bundleData);
        if (!empty($section)) {
          $build['arch_' . $entityTypeId . '_' . $bundleId] = $section;
        }
      }
    }

    return $build;
  }

  /**
   * Builds the architecture table section for a single bundle.
   *
   * @param string $entityTypeId
   *   The entity type ID.
   * @param string $bundleId
   *   The bundle ID.
   * @param array<string, mixed> $bundleData
   *   The bundle architecture data with view_displays.
   *
   * @return array<string, mixed>
   *   The section render array, or empty if no data.
   */
  private function buildBundleArchitectureSection(string $entityTypeId, string $bundleId, array $bundleData): array {
    $viewDisplays = $bundleData['view_displays'] ?? [];

    if (empty($viewDisplays)) {
      return [];
    }

    $firstDisplay = reset($viewDisplays);
    if (!is_array($firstDisplay)) {
      return [];
    }

    $fieldNames = array_keys($firstDisplay);
    $headers = $this->buildArchitectureHeaders($viewDisplays);
    $rows = $this->buildArchitectureRows($fieldNames, $viewDisplays);

    $bundleLabel = (string) ($bundleData['label'] ?? $bundleId);
    $sectionTitle = Html::escape($bundleLabel) . ' (' . Html::escape($entityTypeId) . ':' . Html::escape($bundleId) . ')';

    return $this->ui->section(
      $sectionTitle,
      $this->ui->table($headers, $rows),
      ['open' => FALSE]
    );
  }

  /**
   * Builds table headers for the architecture section.
   *
   * @param array<string, array<string, mixed>> $viewDisplays
   *   The view displays keyed by display mode.
   *
   * @return array<array<string, mixed>>
   *   The header cells array.
   */
  private function buildArchitectureHeaders(array $viewDisplays): array {
    $headers = [$this->ui->header((string) $this->t('Field'))];
    foreach (array_keys($viewDisplays) as $displayMode) {
      $headers[] = $this->ui->header((string) $displayMode);
    }
    return $headers;
  }

  /**
   * Builds table rows for the architecture section.
   *
   * @param array<string> $fieldNames
   *   The field machine names.
   * @param array<string, array<string, mixed>> $viewDisplays
   *   The view displays keyed by display mode.
   *
   * @return array<array<string, mixed>>
   *   The table rows array.
   */
  private function buildArchitectureRows(array $fieldNames, array $viewDisplays): array {
    $rows = [];
    foreach ($fieldNames as $fieldName) {
      $cells = [$this->ui->cell(Html::escape((string) $fieldName))];
      foreach ($viewDisplays as $fields) {
        $formatter = ($fields[$fieldName] ?? ['formatter' => 'hidden'])['formatter'];
        $cells[] = $this->ui->cell($formatter === 'hidden' ? '—' : Html::escape((string) $formatter));
      }
      $rows[] = $this->ui->row($cells);
    }
    return $rows;
  }

  /**
   * Builds the inventory section content (informational table).
   *
   * @param array<string, mixed> $files
   *   The section files data.
   *
   * @return array<string, mixed>
   *   The content render array.
   */
  protected function buildInventoryContent(array $files): array {
    $inventoryData = $files['inventory'] ?? [];
    $entityTypes = $inventoryData['entity_types'] ?? [];

    if (empty($entityTypes)) {
      return $this->buildInventoryEmptyState();
    }

    $totals = $inventoryData['totals'] ?? [];
    $content = $this->buildInventoryContentBase($totals);
    $content['table'] = $this->buildInventoryOverviewTable($entityTypes);
    $this->appendBundleDetails($content, $entityTypes);

    return $content;
  }

  /**
   * Builds the empty state for the inventory section.
   *
   * @return array<string, mixed>
   *   The empty state render array.
   */
  private function buildInventoryEmptyState(): array {
    return [
      '#type' => 'container',
      'info' => $this->buildInfoTextElement(),
      'message' => $this->ui->message(
        (string) $this->t('No content entity types found.'),
        'info'
      ),
    ];
  }

  /**
   * Builds the base content container for the inventory section.
   *
   * @param array<string, int> $totals
   *   The totals array with entity_types, bundles, and fields counts.
   *
   * @return array<string, mixed>
   *   The base content render array with info and summary.
   */
  private function buildInventoryContentBase(array $totals): array {
    return [
      '#type' => 'container',
      'info' => $this->buildInfoTextElement(),
      'summary' => [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => $this->t('@types entity types, @bundles bundles, @fields fields.', [
          '@types' => $totals['entity_types'] ?? 0,
          '@bundles' => $totals['bundles'] ?? 0,
          '@fields' => $totals['fields'] ?? 0,
        ]),
      ],
    ];
  }

  /**
   * Builds the informational text element used in inventory sections.
   *
   * @return array<string, mixed>
   *   The render array for the info text.
   */
  private function buildInfoTextElement(): array {
    return [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#attributes' => ['class' => ['audit-info-text']],
      '#value' => '<em>' . $this->t('This section is informational only and does not affect the audit score.') . '</em>',
    ];
  }

  /**
   * Appends bundle detail sections to the content array.
   *
   * @param array<string, mixed> &$content
   *   The content render array to append to.
   * @param array<string, mixed> $entityTypes
   *   The entity types data.
   */
  private function appendBundleDetails(array &$content, array $entityTypes): void {
    foreach ($entityTypes as $entity_type_id => $entity_type_data) {
      $bundleDetail = $this->buildInventoryBundleDetail($entity_type_id, $entity_type_data);
      if (!empty($bundleDetail)) {
        $content['bundle_detail_' . $entity_type_id] = $bundleDetail;
      }
    }
  }

  /**
   * Builds the overview table for the inventory section.
   *
   * @param array<string, mixed> $entityTypes
   *   The entity types data keyed by entity type ID.
   *
   * @return array<string, mixed>
   *   The table render array.
   */
  private function buildInventoryOverviewTable(array $entityTypes): array {
    $headers = [
      $this->ui->header((string) $this->t('Entity Type')),
      $this->ui->header((string) $this->t('Bundles'), 'center'),
      $this->ui->header((string) $this->t('Fields'), 'center'),
      $this->ui->header((string) $this->t('View Modes'), 'center'),
    ];

    $rows = [];
    foreach ($entityTypes as $entity_type_id => $entity_type_data) {
      $bundleCount = count($entity_type_data['bundles']);
      $fieldCount = 0;
      foreach ($entity_type_data['bundles'] as $bundle_data) {
        $fieldCount += $bundle_data['stats']['field_count'];
      }
      $viewModeCount = count($entity_type_data['view_modes']);

      $rows[] = $this->ui->row([
        $this->ui->itemName((string) $entity_type_data['label'], $entity_type_id),
        $this->ui->cell((string) $bundleCount, ['align' => 'center']),
        $this->ui->cell((string) $fieldCount, ['align' => 'center']),
        $this->ui->cell((string) $viewModeCount, ['align' => 'center']),
      ]);
    }

    return $this->ui->table($headers, $rows, [
      'empty' => (string) $this->t('No entity types found.'),
    ]);
  }

  /**
   * Builds the detailed bundle breakdown for a single entity type.
   *
   * @param string $entity_type_id
   *   The entity type ID.
   * @param array<string, mixed> $entity_type_data
   *   The entity type data including bundles.
   *
   * @return array<string, mixed>
   *   The section render array, or empty array if not applicable.
   */
  private function buildInventoryBundleDetail(string $entity_type_id, array $entity_type_data): array {
    $bundles = $entity_type_data['bundles'] ?? [];
    if (count($bundles) <= 1) {
      return [];
    }

    $bundleRows = $this->buildBundleDetailRows($bundles);

    $sectionTitle = (string) $this->t('@label (@count bundles)', [
      '@label' => (string) $entity_type_data['label'],
      '@count' => count($bundles),
    ]);

    $bundleTable = $this->ui->table(
      $this->getBundleDetailHeaders(),
      $bundleRows,
      ['empty' => (string) $this->t('No bundles found.')]
    );

    return $this->ui->section(
      $sectionTitle,
      $bundleTable,
      ['open' => FALSE]
    );
  }

  /**
   * Returns the table headers for bundle detail tables.
   *
   * @return array<array<string, mixed>>
   *   The header cells array.
   */
  private function getBundleDetailHeaders(): array {
    return [
      $this->ui->header((string) $this->t('Bundle')),
      $this->ui->header((string) $this->t('Fields'), 'center'),
      $this->ui->header((string) $this->t('View Modes'), 'center'),
      $this->ui->header((string) $this->t('Form Modes'), 'center'),
    ];
  }

  /**
   * Builds the sorted table rows for bundle detail tables.
   *
   * @param array<string, mixed> $bundles
   *   The bundles data keyed by bundle ID.
   *
   * @return array<array<string, mixed>>
   *   The table rows sorted by field count descending.
   */
  private function buildBundleDetailRows(array $bundles): array {
    $sortedBundles = $bundles;
    uasort($sortedBundles, function (array $a, array $b): int {
      return ($b['stats']['field_count'] ?? 0) <=> ($a['stats']['field_count'] ?? 0);
    });

    $rows = [];
    foreach ($sortedBundles as $bundle_id => $bundle_data) {
      $rows[] = $this->ui->row([
        $this->ui->itemName((string) ($bundle_data['label'] ?? $bundle_id), $bundle_id),
        $this->ui->cell((string) ($bundle_data['stats']['field_count'] ?? 0), ['align' => 'center']),
        $this->ui->cell((string) count($bundle_data['view_modes'] ?? []), ['align' => 'center']),
        $this->ui->cell((string) count($bundle_data['form_modes'] ?? []), ['align' => 'center']),
      ]);
    }
    return $rows;
  }

  /**
   * Builds the complete inventory.
   *
   * Includes entity types, bundles, fields, and displays.
   *
   * @return array<string, mixed>
   *   The complete inventory array.
   */
  protected function buildCompleteInventory(): array {
    $inventory = [
      'entity_types' => [],
      'totals' => [
        'entity_types' => 0,
        'bundles' => 0,
        'fields' => 0,
      ],
    ];

    $content_entity_types = $this->getContentEntityTypes();

    foreach ($content_entity_types as $entity_type_id => $entity_type) {
      $bundles = $this->entityTypeBundleInfo->getBundleInfo($entity_type_id);

      $all_view_modes = $this->entityDisplayRepository->getViewModeOptions($entity_type_id);
      $all_form_modes = $this->entityDisplayRepository->getFormModeOptions($entity_type_id);

      $entity_type_data = [
        'label' => (string) $entity_type->getLabel(),
        'bundles' => [],
        'view_modes' => [],
        'form_modes' => [],
      ];

      foreach ($bundles as $bundle_id => $bundle_info) {
        $active_view_modes = $this->getActiveViewModes($entity_type_id, $bundle_id, $all_view_modes);
        $active_form_modes = $this->getActiveFormModes($entity_type_id, $bundle_id, $all_form_modes);

        $bundle_data = $this->analyzeBundleFields($entity_type_id, $bundle_id, $bundle_info, $active_view_modes, $active_form_modes);
        $bundle_data['view_modes'] = $active_view_modes;
        $bundle_data['form_modes'] = $active_form_modes;

        $entity_type_data['bundles'][$bundle_id] = $bundle_data;
        $inventory['totals']['bundles']++;
        $inventory['totals']['fields'] += $bundle_data['stats']['field_count'];

        foreach ($active_view_modes as $mode_id => $mode_label) {
          $entity_type_data['view_modes'][$mode_id] = $mode_label;
        }
        foreach ($active_form_modes as $mode_id => $mode_label) {
          $entity_type_data['form_modes'][$mode_id] = $mode_label;
        }
      }

      $inventory['entity_types'][$entity_type_id] = $entity_type_data;
      $inventory['totals']['entity_types']++;
    }

    return $inventory;
  }

  /**
   * Gets active view modes for a bundle.
   *
   * @param string $entity_type_id
   *   The entity type ID.
   * @param string $bundle_id
   *   The bundle ID.
   * @param array<string, mixed> $all_view_modes
   *   All available view modes for the entity type.
   *
   * @return array<string, mixed>
   *   The active view modes.
   */
  protected function getActiveViewModes(string $entity_type_id, string $bundle_id, array $all_view_modes): array {
    $active_modes = [];

    foreach ($all_view_modes as $mode_id => $mode_label) {
      $display = $this->loadViewDisplay($entity_type_id, $bundle_id, $mode_id);
      if ($display && $display->status()) {
        $active_modes[$mode_id] = (string) $mode_label;
      }
    }

    if (empty($active_modes) && isset($all_view_modes['default'])) {
      $active_modes['default'] = (string) $all_view_modes['default'];
    }

    return $active_modes;
  }

  /**
   * Gets active form modes for a bundle.
   *
   * @param string $entity_type_id
   *   The entity type ID.
   * @param string $bundle_id
   *   The bundle ID.
   * @param array<string, mixed> $all_form_modes
   *   All available form modes for the entity type.
   *
   * @return array<string, mixed>
   *   The active form modes.
   */
  protected function getActiveFormModes(string $entity_type_id, string $bundle_id, array $all_form_modes): array {
    $active_modes = [];

    foreach ($all_form_modes as $mode_id => $mode_label) {
      $display = $this->loadFormDisplay($entity_type_id, $bundle_id, $mode_id);
      if ($display && $display->status()) {
        $active_modes[$mode_id] = (string) $mode_label;
      }
    }

    if (empty($active_modes) && isset($all_form_modes['default'])) {
      $active_modes['default'] = (string) $all_form_modes['default'];
    }

    return $active_modes;
  }

  /**
   * Analyzes fields for a specific bundle.
   *
   * @param string $entity_type_id
   *   The entity type ID.
   * @param string $bundle_id
   *   The bundle ID.
   * @param array<string, mixed> $bundle_info
   *   The bundle information.
   * @param array<string, mixed> $active_view_modes
   *   The active view modes.
   * @param array<string, mixed> $active_form_modes
   *   The active form modes.
   *
   * @return array<string, mixed>
   *   The bundle field analysis.
   */
  protected function analyzeBundleFields(string $entity_type_id, string $bundle_id, array $bundle_info, array $active_view_modes, array $active_form_modes): array {
    $fields = $this->entityFieldManager->getFieldDefinitions($entity_type_id, $bundle_id);
    $view_modes = array_keys($active_view_modes);
    $form_modes = array_keys($active_form_modes);

    $field_data = [];
    $hidden_in_all_view_modes = 0;
    $hidden_in_all_form_modes = 0;

    foreach ($fields as $field_name => $field_definition) {
      if (!$field_definition instanceof FieldConfigInterface) {
        continue;
      }

      $field_info = $this->analyzeFieldDisplayVisibility($entity_type_id, $bundle_id, (string) $field_name, $field_definition, $view_modes, $form_modes);

      if ($field_info['hidden_in_all_view_modes']) {
        $hidden_in_all_view_modes++;
      }
      if ($field_info['hidden_in_all_form_modes']) {
        $hidden_in_all_form_modes++;
      }

      $field_data[$field_name] = $field_info;
    }

    return [
      'label' => (string) ($bundle_info['label'] ?? $bundle_id),
      'fields' => $field_data,
      'stats' => [
        'field_count' => count($field_data),
        'hidden_in_all_view_modes' => $hidden_in_all_view_modes,
        'hidden_in_all_form_modes' => $hidden_in_all_form_modes,
      ],
    ];
  }

  /**
   * Analyzes a single field's visibility across view and form modes.
   *
   * @param string $entity_type_id
   *   The entity type ID.
   * @param string $bundle_id
   *   The bundle ID.
   * @param string $field_name
   *   The field machine name.
   * @param \Drupal\field\FieldConfigInterface $field_definition
   *   The field configuration.
   * @param array<string> $view_modes
   *   The active view mode IDs.
   * @param array<string> $form_modes
   *   The active form mode IDs.
   *
   * @return array<string, mixed>
   *   The field info with visibility data.
   */
  private function analyzeFieldDisplayVisibility(string $entity_type_id, string $bundle_id, string $field_name, FieldConfigInterface $field_definition, array $view_modes, array $form_modes): array {
    $field_info = [
      'label' => (string) $field_definition->getLabel(),
      'type' => $field_definition->getType(),
      'required' => $field_definition->isRequired(),
      'view_modes' => [],
      'form_modes' => [],
    ];

    $viewModeVisibility = $this->analyzeViewModeVisibility($entity_type_id, $bundle_id, $field_name, $view_modes);
    $field_info['view_modes'] = $viewModeVisibility['modes'];
    $field_info['hidden_in_all_view_modes'] = !$viewModeVisibility['any_visible'];

    $formModeVisibility = $this->analyzeFormModeVisibility($entity_type_id, $bundle_id, $field_name, $form_modes);
    $field_info['form_modes'] = $formModeVisibility['modes'];
    $field_info['hidden_in_all_form_modes'] = !$formModeVisibility['any_visible'];

    return $field_info;
  }

  /**
   * Analyzes field visibility across view modes.
   *
   * @param string $entity_type_id
   *   The entity type ID.
   * @param string $bundle_id
   *   The bundle ID.
   * @param string $field_name
   *   The field machine name.
   * @param array<string> $view_modes
   *   The active view mode IDs.
   *
   * @return array{modes: array<string, array<string, mixed>>, any_visible: bool}
   *   The visibility data with modes and whether any are visible.
   */
  private function analyzeViewModeVisibility(string $entity_type_id, string $bundle_id, string $field_name, array $view_modes): array {
    $modes = [];
    $anyVisible = FALSE;
    foreach ($view_modes as $view_mode) {
      $display = $this->loadViewDisplay($entity_type_id, $bundle_id, $view_mode);
      $component = $display ? $display->getComponent($field_name) : NULL;
      $modes[$view_mode] = [
        'visible' => $component !== NULL,
        'type' => $component['type'] ?? NULL,
        'weight' => $component['weight'] ?? NULL,
      ];
      if ($component !== NULL) {
        $anyVisible = TRUE;
      }
    }
    return ['modes' => $modes, 'any_visible' => $anyVisible];
  }

  /**
   * Analyzes field visibility across form modes.
   *
   * @param string $entity_type_id
   *   The entity type ID.
   * @param string $bundle_id
   *   The bundle ID.
   * @param string $field_name
   *   The field machine name.
   * @param array<string> $form_modes
   *   The active form mode IDs.
   *
   * @return array{modes: array<string, array<string, mixed>>, any_visible: bool}
   *   The visibility data with modes and whether any are visible.
   */
  private function analyzeFormModeVisibility(string $entity_type_id, string $bundle_id, string $field_name, array $form_modes): array {
    $modes = [];
    $anyVisible = FALSE;
    foreach ($form_modes as $form_mode) {
      $display = $this->loadFormDisplay($entity_type_id, $bundle_id, $form_mode);
      $component = $display ? $display->getComponent($field_name) : NULL;
      $modes[$form_mode] = [
        'visible' => $component !== NULL,
        'type' => $component['type'] ?? NULL,
        'weight' => $component['weight'] ?? NULL,
      ];
      if ($component !== NULL) {
        $anyVisible = TRUE;
      }
    }
    return ['modes' => $modes, 'any_visible' => $anyVisible];
  }

  /**
   * Loads a view display configuration.
   */
  protected function loadViewDisplay(string $entity_type_id, string $bundle_id, string $view_mode): ?EntityViewDisplayInterface {
    $display = $this->entityTypeManager
      ->getStorage('entity_view_display')
      ->load($entity_type_id . '.' . $bundle_id . '.' . $view_mode);
    return $display instanceof EntityViewDisplayInterface ? $display : NULL;
  }

  /**
   * Loads a form display configuration.
   */
  protected function loadFormDisplay(string $entity_type_id, string $bundle_id, string $form_mode): ?EntityFormDisplayInterface {
    $display = $this->entityTypeManager
      ->getStorage('entity_form_display')
      ->load($entity_type_id . '.' . $bundle_id . '.' . $form_mode);
    return $display instanceof EntityFormDisplayInterface ? $display : NULL;
  }

  /**
   * Gets all content entity types.
   *
   * @return array<string, mixed>
   *   The content entity types.
   */
  protected function getContentEntityTypes(): array {
    $entity_types = [];

    foreach ($this->entityTypeManager->getDefinitions() as $entity_type_id => $entity_type) {
      if ($entity_type->getGroup() === 'content' && !in_array($entity_type_id, self::EXCLUDED_ENTITY_TYPES, TRUE)) {
        $entity_types[$entity_type_id] = $entity_type;
      }
    }

    return $entity_types;
  }

  /**
   * Calculates statistics from inventory.
   *
   * Uses the new severity calculation:
   * - Error (critical): count > error_threshold (limit * 1.2)
   * - Warning: count > limit AND count <= error_threshold
   * - OK: count <= limit.
   *
   * @param array<string, mixed> $inventory
   *   The complete inventory data.
   * @param array<string, mixed> $config
   *   The limits and thresholds configuration.
   *
   * @return array<string, mixed>
   *   The calculated statistics.
   */
  protected function calculateStats(array $inventory, array $config): array {
    /** @var array<string, mixed> $limits */
    $limits = $config['limits'];
    /** @var array<string, mixed> $errorThresholds */
    $errorThresholds = $config['error_thresholds'];

    $stats = [
      'total_entity_types' => $inventory['totals']['entity_types'],
      'total_bundles' => $inventory['totals']['bundles'],
      'total_fields' => $inventory['totals']['fields'],
      'bundles_field_critical' => 0,
      'bundles_field_warning' => 0,
      'bundles_view_mode_critical' => 0,
      'bundles_view_mode_warning' => 0,
      'bundles_form_mode_critical' => 0,
      'bundles_form_mode_warning' => 0,
      'fields_unused' => 0,
      'fields_not_displayed' => 0,
      'fields_not_in_form' => 0,
    ];

    foreach ($inventory['entity_types'] as $entity_type_id => $entity_type_data) {
      foreach ($entity_type_data['bundles'] as $bundle_id => $bundle_data) {
        $this->accumulateBundleThresholdStats($stats, $bundle_data, $limits, $errorThresholds);
        $this->accumulateFieldVisibilityStats($stats, $bundle_data, (string) $entity_type_id, (string) $bundle_id);
      }
    }

    return $stats;
  }

  /**
   * Accumulates threshold-based stats for a single bundle.
   *
   * Checks field count, view modes, and form modes against limits
   * and error thresholds.
   *
   * @param array<string, int> &$stats
   *   The stats array to accumulate into.
   * @param array<string, mixed> $bundle_data
   *   The bundle data.
   * @param array<string, mixed> $limits
   *   The configured limits.
   * @param array<string, mixed> $errorThresholds
   *   The error thresholds.
   */
  private function accumulateBundleThresholdStats(array &$stats, array $bundle_data, array $limits, array $errorThresholds): void {
    $thresholdChecks = [
      [
        'value' => $bundle_data['stats']['field_count'],
        'limit_key' => 'fields',
        'critical_key' => 'bundles_field_critical',
        'warning_key' => 'bundles_field_warning',
      ],
      [
        'value' => count($bundle_data['view_modes'] ?? []),
        'limit_key' => 'view_modes',
        'critical_key' => 'bundles_view_mode_critical',
        'warning_key' => 'bundles_view_mode_warning',
      ],
      [
        'value' => count($bundle_data['form_modes'] ?? []),
        'limit_key' => 'form_modes',
        'critical_key' => 'bundles_form_mode_critical',
        'warning_key' => 'bundles_form_mode_warning',
      ],
    ];

    foreach ($thresholdChecks as $check) {
      if ($check['value'] > $errorThresholds[$check['limit_key']]) {
        $stats[$check['critical_key']]++;
      }
      elseif ($check['value'] > $limits[$check['limit_key']]) {
        $stats[$check['warning_key']]++;
      }
    }
  }

  /**
   * Accumulates field visibility stats for a single bundle.
   *
   * Counts unused, not-displayed, and not-in-form fields, except the fields
   * allowed to be hidden.
   *
   * @param array<string, int> &$stats
   *   The stats array to accumulate into.
   * @param array<string, mixed> $bundle_data
   *   The bundle data.
   * @param string $entity_type_id
   *   The entity type ID.
   * @param string $bundle_id
   *   The bundle ID.
   */
  private function accumulateFieldVisibilityStats(array &$stats, array $bundle_data, string $entity_type_id, string $bundle_id): void {
    foreach ($bundle_data['fields'] as $field_name => $field_info) {
      $hidden_in_view = $field_info['hidden_in_all_view_modes'] ?? FALSE;
      $hidden_in_form = $field_info['hidden_in_all_form_modes'] ?? FALSE;

      if (($hidden_in_view || $hidden_in_form) && $this->isFieldAllowedHidden($entity_type_id, $bundle_id, (string) $field_name)) {
        continue;
      }

      if ($hidden_in_view && $hidden_in_form) {
        $stats['fields_unused']++;
      }
      elseif ($hidden_in_view) {
        $stats['fields_not_displayed']++;
      }
      elseif ($hidden_in_form) {
        $stats['fields_not_in_form']++;
      }
    }
  }

  /**
   * Calculates scores for all factors.
   *
   * Score penalties:
   * - Critical (error): -25 points per bundle
   * - Warning: -10 points per bundle.
   *
   * @param array<string, mixed> $inventory
   *   The complete inventory data.
   * @param array<string, mixed> $config
   *   The limits and thresholds configuration.
   *
   * @return array<string, mixed>
   *   The calculated scores.
   */
  protected function calculateScores(array $inventory, array $config): array {
    $stats = $this->calculateStats($inventory, $config);
    $factors = [];

    // Unused fields score - penalizes heavily: -10 points per field.
    $fields_unused = $stats['fields_unused'];
    $unused_score = $fields_unused === 0 ? 100 : max(0, 100 - ($fields_unused * 10));
    $factors['unused_fields'] = [
      'score' => $unused_score,
      'weight' => self::SCORE_WEIGHTS['unused_fields'],
      'label' => (string) $this->t('Unused Fields'),
      'description' => $fields_unused === 0
        ? (string) $this->t('All fields are used in displays or forms')
        : $this->plainText($this->t('@count fields possibly unused', ['@count' => $fields_unused])),
    ];

    // Field visibility score - penalizes lightly: -2 points per field.
    $notice_fields = $stats['fields_not_displayed'] + $stats['fields_not_in_form'];
    $visibility_score = $notice_fields === 0 ? 100 : max(70, 100 - ($notice_fields * 2));
    $factors['field_visibility'] = [
      'score' => $visibility_score,
      'weight' => self::SCORE_WEIGHTS['field_visibility'],
      'label' => (string) $this->t('Field Visibility'),
      'description' => $notice_fields === 0
        ? (string) $this->t('All fields visible in displays and forms')
        : $this->plainText($this->t('@count fields with partial visibility', ['@count' => $notice_fields])),
    ];

    // Field count score: critical -25, warning -10.
    $bundles_field_critical = $stats['bundles_field_critical'];
    $bundles_field_warning = $stats['bundles_field_warning'];
    $field_penalty = ($bundles_field_critical * 25) + ($bundles_field_warning * 10);
    $field_score = max(0, 100 - $field_penalty);
    $factors['field_count'] = [
      'score' => $field_score,
      'weight' => self::SCORE_WEIGHTS['field_count'],
      'label' => (string) $this->t('Field Count'),
      'description' => ($bundles_field_critical + $bundles_field_warning) === 0
        ? (string) $this->t('All bundles have reasonable field counts')
        : $this->plainText($this->t('@count bundles have field count issues', ['@count' => $bundles_field_critical + $bundles_field_warning])),
    ];

    // View modes score: critical -25, warning -10.
    $bundles_view_critical = $stats['bundles_view_mode_critical'];
    $bundles_view_warning = $stats['bundles_view_mode_warning'];
    $view_mode_penalty = ($bundles_view_critical * 25) + ($bundles_view_warning * 10);
    $view_modes_score = max(0, 100 - $view_mode_penalty);
    $factors['view_modes'] = [
      'score' => $view_modes_score,
      'weight' => self::SCORE_WEIGHTS['view_modes'],
      'label' => (string) $this->t('View Modes'),
      'description' => ($bundles_view_critical + $bundles_view_warning) === 0
        ? (string) $this->t('All bundles have reasonable view mode counts')
        : $this->plainText($this->t('@count bundles have view mode issues', ['@count' => $bundles_view_critical + $bundles_view_warning])),
    ];

    // Form modes score: critical -25, warning -10.
    $bundles_form_critical = $stats['bundles_form_mode_critical'];
    $bundles_form_warning = $stats['bundles_form_mode_warning'];
    $form_mode_penalty = ($bundles_form_critical * 25) + ($bundles_form_warning * 10);
    $form_modes_score = max(0, 100 - $form_mode_penalty);
    $factors['form_modes'] = [
      'score' => $form_modes_score,
      'weight' => self::SCORE_WEIGHTS['form_modes'],
      'label' => (string) $this->t('Form Modes'),
      'description' => ($bundles_form_critical + $bundles_form_warning) === 0
        ? (string) $this->t('All bundles have reasonable form mode counts')
        : $this->plainText($this->t('@count bundles have form mode issues', ['@count' => $bundles_form_critical + $bundles_form_warning])),
    ];

    return [
      'factors' => $factors,
    ];
  }

  /**
   * Finds field storages that have no field instance on any bundle.
   *
   * @return array<string, mixed>
   *   Result array (createResult format).
   */
  protected function analyzeOrphanedStorage(): array {
    $results = [];
    $count = 0;

    if ($this->entityTypeManager->hasDefinition('field_storage_config')
      && $this->entityTypeManager->hasDefinition('field_config')) {
      $used = [];
      foreach ($this->entityTypeManager->getStorage('field_config')->loadMultiple() as $field_config) {
        if ($field_config instanceof FieldConfigInterface) {
          $used[$field_config->getTargetEntityTypeId() . '.' . $field_config->getName()] = TRUE;
        }
      }

      foreach ($this->entityTypeManager->getStorage('field_storage_config')->loadMultiple() as $storage) {
        if (!$storage instanceof FieldStorageConfigInterface) {
          continue;
        }
        $entity_type = $storage->getTargetEntityTypeId();
        $field_name = $storage->getName();
        if (isset($used[$entity_type . '.' . $field_name])) {
          continue;
        }
        $count++;
        $results[] = $this->createResultItem(
          'warning',
          'ORPHANED_FIELD_STORAGE',
          $this->t("Field storage '@field' (@type) has no field instances.", [
            '@field' => $field_name,
            '@type' => $entity_type,
          ]),
          [
            'entity_type' => $entity_type,
            'field_name' => $field_name,
            'recommendation' => (string) $this->t('Delete the unused field storage, or create a field instance that uses it.'),
            'tags' => ['fields', 'cleanup'],
          ]
        );
      }
    }

    return $this->createResult($results, 0, $count, 0);
  }

  /**
   * Finds configurable fields that have no help text.
   *
   * @return array<string, mixed>
   *   Result array (createResult format).
   */
  protected function analyzeMissingDescriptions(): array {
    $results = [];
    $count = 0;

    if ($this->entityTypeManager->hasDefinition('field_config')) {
      foreach ($this->entityTypeManager->getStorage('field_config')->loadMultiple() as $field_config) {
        if (!$field_config instanceof FieldConfigInterface) {
          continue;
        }
        if (trim((string) $field_config->getDescription()) !== '') {
          continue;
        }
        $count++;
        $results[] = $this->createResultItem(
          'notice',
          'MISSING_FIELD_DESCRIPTION',
          $this->t("Field '@field' on '@type.@bundle' has no help text.", [
            '@field' => $field_config->getName(),
            '@type' => $field_config->getTargetEntityTypeId(),
            '@bundle' => (string) $field_config->getTargetBundle(),
          ]),
          [
            'entity_type' => $field_config->getTargetEntityTypeId(),
            'bundle' => $field_config->getTargetBundle(),
            'field_name' => $field_config->getName(),
            'recommendation' => (string) $this->t('Add a description so content editors understand what to enter in this field.'),
            'tags' => ['fields', 'documentation'],
          ]
        );
      }
    }

    return $this->createResult($results, 0, 0, $count);
  }

  /**
   * Builds a simple penalty-based score factor for a field quality check.
   *
   * @param string $key
   *   The SCORE_WEIGHTS key.
   * @param string $label
   *   The factor label.
   * @param int $count
   *   Number of issues.
   * @param int $penalty
   *   Points subtracted per issue.
   * @param string $ok_message
   *   Description when there are no issues.
   * @param string $issue_message
   *   Description when there are issues.
   *
   * @return array<string, mixed>
   *   Score factor array.
   */
  protected function buildFieldQualityFactor(string $key, string $label, int $count, int $penalty, string $ok_message, string $issue_message): array {
    return [
      'score' => $count === 0 ? 100 : max(0, 100 - ($count * $penalty)),
      'weight' => self::SCORE_WEIGHTS[$key],
      'label' => $label,
      'description' => $count === 0
        ? $ok_message
        : $issue_message,
    ];
  }

  /**
   * Builds the render content for the orphaned field storage section.
   *
   * @param array<string, mixed> $files
   *   The _files data.
   *
   * @return array<string, mixed>
   *   Render array.
   */
  protected function buildOrphanedStorageContent(array $files): array {
    $data = $files['orphaned_storage'] ?? [];
    return $this->ui->buildIssueListFromResults(
      $data['results'] ?? [],
      (string) $this->t('No orphaned field storages. Every storage has at least one instance.'),
      function (array $item, $ui): array {
        $details = $item['details'] ?? [];
        return [
          'severity' => $ui->normalizeSeverity($item['severity'] ?? 'warning'),
          'code' => $item['code'] ?? 'ORPHANED_FIELD_STORAGE',
          'file' => (string) ($details['entity_type'] ?? '') . '.' . (string) ($details['field_name'] ?? ''),
          'label' => $item['message'] ?? '',
          'description' => ['#markup' => '<p>' . htmlspecialchars((string) ($details['recommendation'] ?? ''), ENT_QUOTES, 'UTF-8') . '</p>'],
          'tags' => $details['tags'] ?? ['fields'],
        ];
      }
    );
  }

  /**
   * Builds the render content for the missing field descriptions section.
   *
   * @param array<string, mixed> $files
   *   The _files data.
   *
   * @return array<string, mixed>
   *   Render array.
   */
  protected function buildMissingDescriptionsContent(array $files): array {
    $data = $files['missing_descriptions'] ?? [];
    return $this->ui->buildIssueListFromResults(
      $data['results'] ?? [],
      (string) $this->t('All configurable fields have help text.'),
      function (array $item, $ui): array {
        $details = $item['details'] ?? [];
        return [
          'severity' => $ui->normalizeSeverity($item['severity'] ?? 'notice'),
          'code' => $item['code'] ?? 'MISSING_FIELD_DESCRIPTION',
          'file' => (string) ($details['entity_type'] ?? '') . '.' . (string) ($details['bundle'] ?? '') . '.' . (string) ($details['field_name'] ?? ''),
          'label' => $item['message'] ?? '',
          'description' => ['#markup' => '<p>' . htmlspecialchars((string) ($details['recommendation'] ?? ''), ENT_QUOTES, 'UTF-8') . '</p>'],
          'tags' => $details['tags'] ?? ['fields'],
        ];
      }
    );
  }

}
