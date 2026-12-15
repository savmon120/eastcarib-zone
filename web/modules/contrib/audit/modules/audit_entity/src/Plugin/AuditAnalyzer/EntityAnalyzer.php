<?php

declare(strict_types=1);

namespace Drupal\audit_entity\Plugin\AuditAnalyzer;

use Drupal\audit\Attribute\AuditAnalyzer;
use Drupal\audit\AuditAnalyzerBase;
use Drupal\Component\Utility\Html;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\Database\Query\SelectInterface;
use Drupal\Core\Entity\ContentEntityNullStorage;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityTypeBundleInfoInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Entity\Sql\SqlEntityStorageInterface;
use Drupal\Core\Field\FieldStorageDefinitionInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Analyzes content volume, revisions, and translation coverage.
 */
#[AuditAnalyzer(
  id: 'entity',
  label: new TranslatableMarkup('Entity Content Analysis'),
  description: new TranslatableMarkup('Analyzes content volume, revision counts, and translation coverage by entity type and bundle.'),
  menu_title: new TranslatableMarkup('Entities'),
  output_directory: 'entity',
  weight: 1,
)]
class EntityAnalyzer extends AuditAnalyzerBase {

  /**
   * Score weights for different factors.
   */
  protected const SCORE_WEIGHTS = [
    'empty_bundles' => 25,
    'unpublished_bundles' => 20,
    'revision_bloat' => 25,
    'revision_table_size' => 15,
    'translation_coverage' => 15,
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
    'webform_submission',
  ];

  /**
   * The entity type bundle info service.
   */
  protected EntityTypeBundleInfoInterface $bundleInfo;

  /**
   * The entity field manager service.
   */
  protected EntityFieldManagerInterface $fieldManager;

  /**
   * The language manager service.
   */
  protected LanguageManagerInterface $languageManager;

  /**
   * Cached module configuration.
   */
  protected ?ImmutableConfig $moduleConfig = NULL;

  /**
   * Cached revision data collected during analyze().
   *
   * @var array<string, array<int, array<string, mixed>>>
   */
  protected array $revisionData = [];

  /**
   * Cached revision table size data.
   *
   * @var array<string, mixed>|null
   */
  protected ?array $revisionTableData = NULL;

  /**
   * Cached revision counts per entity type and bundle.
   *
   * @var array<string, array<string, int>>
   */
  protected array $revisionCountsByBundle = [];

  /**
   * Highest revision count any single entity can have, per entity type.
   *
   * Derived from the per-bundle totals: in a group of R revisions of E
   * entities, no entity has more than R - E + 1 revisions. Only set for the
   * entity types whose totals could be counted.
   *
   * @var array<string, int>
   */
  protected array $maxRevisionsPerEntity = [];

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
    $instance->bundleInfo = $container->get('entity_type.bundle.info');
    $instance->fieldManager = $container->get('entity_field.manager');
    $instance->database = $container->get('database');
    $instance->languageManager = $container->get('language_manager');
    $instance->configFactory = $container->get('config.factory');
    return $instance;
  }

  /**
   * Gets the module configuration.
   */
  protected function getModuleConfig(): ImmutableConfig {
    if ($this->moduleConfig === NULL) {
      $this->moduleConfig = $this->configFactory->get('audit_entity.settings');
    }
    return $this->moduleConfig;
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
      'empty_bundle_threshold' => [
        '#type' => 'number',
        '#title' => $this->t('Empty bundle threshold'),
        '#description' => $this->t('Minimum entities required for a bundle to not be considered empty.'),
        '#default_value' => $config['empty_bundle_threshold'] ?? 1,
        '#min' => 0,
        '#max' => 100,
      ],
      'ignored_bundles' => [
        '#type' => 'textarea',
        '#title' => $this->t('Bundles allowed to be empty'),
        '#description' => $this->t('Bundles that are legitimately empty on this site, such as transactional or user-generated content (orders, profiles, comments), one per line as entity_type:bundle, or entity_type:* for all bundles of an entity type. They are listed as acknowledged information and do not affect the score.'),
        '#default_value' => $config['ignored_bundles'] ?? '',
        '#rows' => 4,
      ],
      'revision_threshold_node' => [
        '#type' => 'number',
        '#title' => $this->t('Node revision threshold'),
        '#description' => $this->t('Flag nodes with more revisions than this.'),
        '#default_value' => $config['revision_threshold_node'] ?? 100,
        '#min' => 10,
        '#max' => 1000,
      ],
      'revision_threshold_paragraph' => [
        '#type' => 'number',
        '#title' => $this->t('Paragraph revision threshold'),
        '#default_value' => $config['revision_threshold_paragraph'] ?? 50,
        '#min' => 10,
        '#max' => 500,
      ],
      'revision_table_size_threshold_mb' => [
        '#type' => 'number',
        '#title' => $this->t('Revision tables size threshold (MB)'),
        '#description' => $this->t('Flag if revision tables exceed this size.'),
        '#default_value' => $config['revision_table_size_threshold_mb'] ?? 100,
        '#min' => 10,
        '#max' => 10000,
      ],
    ];
  }

  /**
   * Gets the minimum translation percentage from audit_i18n if available.
   *
   * Falls back to 80% default if audit_i18n module is not installed.
   *
   * @return int
   *   The minimum translation percentage threshold.
   */
  protected function getMinTranslationPercentage(): int {
    if ($this->configFactory->get('audit_i18n.settings')->get('min_translation_percentage') !== NULL) {
      return (int) $this->configFactory->get('audit_i18n.settings')->get('min_translation_percentage');
    }
    return 80;
  }

  /**
   * {@inheritdoc}
   *
   * @return array<string, mixed>
   *   The analysis results.
   */
  public function analyze(): array {
    $contentEntityTypes = $this->getContentEntityTypes();
    $results = [];

    foreach ($contentEntityTypes as $entityTypeId => $entityType) {
      $bundleData = $this->analyzeEntityType($entityTypeId, $entityType);
      $results[$entityTypeId] = $bundleData;
    }

    // Collect revision counts per bundle for the entity summary. This also
    // finds the entity types where no entity can reach the revision
    // threshold, which skips their per-entity revision scan below.
    $this->collectRevisionCountsByBundle($contentEntityTypes);

    // Collect revision data for all entity types.
    $this->collectRevisionData($results);

    // Calculate scores.
    $scoreFactors = [];
    $scoreFactors['empty_bundles'] = $this->calculateEmptyBundleScore($results);
    $scoreFactors['unpublished_bundles'] = $this->calculateUnpublishedBundleScore($results);
    $scoreFactors['revision_bloat'] = $this->calculateRevisionBloatScore();
    $scoreFactors['revision_table_size'] = $this->calculateRevisionTableSizeScore();
    $scoreFactors['translation_coverage'] = $this->calculateTranslationCoverageScore($results);

    return [
      '_files' => [
        'content_inventory' => $this->buildContentInventoryFile($results),
        'revision_analysis' => $this->buildRevisionAnalysisFile(),
        'translation_coverage' => $this->buildTranslationCoverageFile($results),
        'entity_summary' => $this->buildEntitySummaryFile($results),
        'revision_table_sizes' => $this->buildRevisionTableSizesFile(),
      ],
      'score' => [
        'factors' => $scoreFactors,
      ],
    ];
  }

  /**
   * {@inheritdoc}
   *
   * @return array<string, mixed>
   *   The audit checks configuration.
   */
  public function getAuditChecks(): array {
    return [
      'content_inventory' => [
        'label' => $this->t('Content Inventory'),
        'description' => $this->t('Detects empty bundles and bundles with only unpublished content.'),
        'affects_score' => TRUE,
        'weight' => self::SCORE_WEIGHTS['empty_bundles'] + self::SCORE_WEIGHTS['unpublished_bundles'],
        'file_key' => 'content_inventory',
        'score_factor_key' => 'empty_bundles',
      ],
      'revision_analysis' => [
        'label' => $this->t('Revision Analysis'),
        'description' => $this->t('Identifies entities with excessive revision counts that may indicate revision bloat.'),
        'affects_score' => TRUE,
        'weight' => self::SCORE_WEIGHTS['revision_bloat'] + self::SCORE_WEIGHTS['revision_table_size'],
        'file_key' => 'revision_analysis',
        'score_factor_key' => 'revision_bloat',
      ],
      'translation_coverage' => [
        'label' => $this->t('Translation Coverage'),
        'description' => $this->t('Analyzes content translation completeness across languages.'),
        'affects_score' => TRUE,
        'weight' => self::SCORE_WEIGHTS['translation_coverage'],
        'file_key' => 'translation_coverage',
        'score_factor_key' => 'translation_coverage',
      ],
      'entity_summary' => [
        'label' => $this->t('Entity Summary'),
        'description' => $this->t('Overview of all entity types, bundles, and content counts. Informational only.'),
        'affects_score' => FALSE,
        'weight' => 0,
        'file_key' => 'entity_summary',
        'score_factor_key' => NULL,
      ],
      'revision_table_sizes' => [
        'label' => $this->t('Revision Table Sizes'),
        'description' => $this->t('Size of all revision-related database tables. Informational only.'),
        'affects_score' => FALSE,
        'weight' => 0,
        'file_key' => 'revision_table_sizes',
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
      'content_inventory' => $this->buildContentInventoryContent($files),
      'revision_analysis' => $this->buildRevisionAnalysisContent($files),
      'translation_coverage' => $this->buildTranslationCoverageContent($files),
      'entity_summary' => $this->buildEntitySummaryContent($files),
      'revision_table_sizes' => $this->buildRevisionTableSizesContent($files),
      default => [],
    };
  }

  /**
   * Get all content entity types (excluding internal ones).
   *
   * @return array<string, \Drupal\Core\Entity\EntityTypeInterface>
   *   The content entity types.
   */
  protected function getContentEntityTypes(): array {
    $entityTypes = [];
    foreach ($this->entityTypeManager->getDefinitions() as $entityTypeId => $entityType) {
      // Entity types without storage (contact messages) can never have
      // content.
      if ($entityType->getGroup() === 'content'
        && !in_array($entityTypeId, self::EXCLUDED_ENTITY_TYPES, TRUE)
        && !is_a((string) $entityType->getStorageClass(), ContentEntityNullStorage::class, TRUE)) {
        $entityTypes[$entityTypeId] = $entityType;
      }
    }
    return $entityTypes;
  }

  /**
   * Checks whether a bundle is listed in ignored_bundles.
   *
   * @param string $entityTypeId
   *   The entity type ID.
   * @param string $bundleId
   *   The bundle ID.
   *
   * @return bool
   *   TRUE for entity_type:bundle or entity_type:* entries.
   */
  protected function isBundleAllowedEmpty(string $entityTypeId, string $bundleId): bool {
    $entries = $this->splitLines((string) ($this->getModuleConfig()->get('ignored_bundles') ?? ''));
    return in_array($entityTypeId . ':' . $bundleId, $entries, TRUE)
      || in_array($entityTypeId . ':*', $entries, TRUE);
  }

  /**
   * Analyze a single entity type - get counts for all bundles.
   *
   * @param string $entityTypeId
   *   The entity type ID.
   * @param \Drupal\Core\Entity\EntityTypeInterface $entityType
   *   The entity type definition.
   *
   * @return array<string, array<string, mixed>>
   *   Bundle data keyed by bundle ID.
   */
  protected function analyzeEntityType(string $entityTypeId, EntityTypeInterface $entityType): array {
    $bundleInfo = $this->bundleInfo->getBundleInfo($entityTypeId);
    $bundleIds = array_map('strval', array_keys($bundleInfo));
    $counts = $this->getBundleCounts($entityTypeId, $entityType, $bundleIds);
    $languageCounts = $this->getBundleLanguageCounts($entityTypeId, $entityType, $bundleIds);
    $bundleData = [];

    foreach ($bundleInfo as $bundleId => $bundleLabel) {
      $bundleData[$bundleId] = [
        'label' => $bundleLabel['label'] ?? $bundleId,
        'counts' => $counts[(string) $bundleId] ?? ['total' => 0, 'published' => 0, 'unpublished' => 0],
        'language_counts' => $languageCounts[(string) $bundleId] ?? [],
      ];
    }

    return $bundleData;
  }

  /**
   * Get entity counts per bundle (total, published, unpublished).
   *
   * Runs one aggregate query per entity type instead of two entity queries
   * per bundle. The counts are the same as those of an entity count query
   * with conditions on the bundle and the published status: an entity is
   * counted once per status any of its translations has.
   *
   * @param string $entityTypeId
   *   The entity type ID.
   * @param \Drupal\Core\Entity\EntityTypeInterface $entityType
   *   The entity type definition.
   * @param list<string> $bundleIds
   *   The bundle IDs of the entity type.
   *
   * @return array<string, array<string, int>>
   *   Counts with total, published and unpublished keys, keyed by bundle ID.
   */
  protected function getBundleCounts(string $entityTypeId, EntityTypeInterface $entityType, array $bundleIds): array {
    $empty = ['total' => 0, 'published' => 0, 'unpublished' => 0];
    try {
      $bundleKey = $entityType->getKey('bundle');
      $groupKeys = $this->getBundleCountGroupKeys($entityTypeId, $entityType);

      $query = $this->buildCountQuery($entityTypeId, $entityType, $groupKeys);
      if ($query === NULL) {
        return $this->getBundleCountsWithEntityQueries($entityTypeId, $entityType, $bundleIds);
      }

      $counts = $this->accumulateStatusCounts($query->execute() ?? [], (bool) $bundleKey, isset($groupKeys['status']));

      $result = [];
      foreach ($bundleIds as $bundleId) {
        $result[$bundleId] = $counts[$bundleKey ? $bundleId : ''] ?? $empty;
      }
      return $result;
    }
    catch (\Exception $e) {
      return array_fill_keys($bundleIds, $empty);
    }
  }

  /**
   * Gets the fields the bundle count query groups by.
   *
   * Without a bundle key the total is counted without conditions and
   * everything is reported as published.
   *
   * @param string $entityTypeId
   *   The entity type ID.
   * @param \Drupal\Core\Entity\EntityTypeInterface $entityType
   *   The entity type definition.
   *
   * @return array<string, string>
   *   Field names keyed by the alias of the selected value.
   */
  private function getBundleCountGroupKeys(string $entityTypeId, EntityTypeInterface $entityType): array {
    $bundleKey = $entityType->getKey('bundle');
    $statusKey = $entityType->getKey('published');
    $baseFields = $this->fieldManager->getBaseFieldDefinitions($entityTypeId);
    $hasStatus = !empty($statusKey) && isset($baseFields[$statusKey]);

    $groupKeys = $bundleKey ? ['bundle' => $bundleKey] : [];
    if ($hasStatus && $bundleKey) {
      $groupKeys['status'] = $statusKey;
    }
    return $groupKeys;
  }

  /**
   * Sums the rows of the bundle count query per bundle.
   *
   * @param iterable<\stdClass> $rows
   *   The result rows with bundle, status and entity_count values.
   * @param bool $hasBundleKey
   *   Whether the rows are grouped by bundle.
   * @param bool $hasStatus
   *   Whether the rows are grouped by published status.
   *
   * @return array<string, array<string, int>>
   *   Counts with total, published and unpublished keys, keyed by bundle ID
   *   ('' without a bundle key).
   */
  private function accumulateStatusCounts(iterable $rows, bool $hasBundleKey, bool $hasStatus): array {
    $counts = [];
    foreach ($rows as $row) {
      $bundleId = $hasBundleKey ? (string) $row->bundle : '';
      $count = (int) $row->entity_count;
      if (!$hasStatus) {
        $counts[$bundleId] = ['total' => $count, 'published' => $count, 'unpublished' => 0];
        continue;
      }
      $entry = $counts[$bundleId] ?? ['total' => 0, 'published' => 0, 'unpublished' => 0];
      $status = (int) $row->status;
      if ($status === 1) {
        $entry['published'] += $count;
      }
      elseif ($status === 0) {
        $entry['unpublished'] += $count;
      }
      $entry['total'] = $entry['published'] + $entry['unpublished'];
      $counts[$bundleId] = $entry;
    }
    return $counts;
  }

  /**
   * Get language distribution per bundle.
   *
   * Runs one aggregate query per entity type instead of one entity query
   * per bundle and language. An entity is counted once for every language
   * it has a translation in.
   *
   * @param string $entityTypeId
   *   The entity type ID.
   * @param \Drupal\Core\Entity\EntityTypeInterface $entityType
   *   The entity type definition.
   * @param list<string> $bundleIds
   *   The bundle IDs of the entity type.
   *
   * @return array<string, array<string, array<string, int>>>
   *   Language counts keyed by bundle ID and langcode.
   */
  protected function getBundleLanguageCounts(string $entityTypeId, EntityTypeInterface $entityType, array $bundleIds): array {
    $languages = $this->languageManager->getLanguages();
    if (count($languages) <= 1) {
      return [];
    }

    try {
      $bundleKey = $entityType->getKey('bundle');
      $langcodeKey = $entityType->getKey('langcode');

      if (empty($langcodeKey)) {
        return [];
      }

      $counts = $this->queryLanguageCounts($entityTypeId, $entityType, $langcodeKey, array_map('strval', array_keys($languages)));
      if ($counts === NULL) {
        return $this->getBundleLanguageCountsWithEntityQueries($entityTypeId, $entityType, $bundleIds);
      }

      $result = [];
      foreach ($bundleIds as $bundleId) {
        $result[$bundleId] = $this->buildLanguageCounts($counts[$bundleKey ? $bundleId : ''] ?? [], array_keys($languages));
      }
      return $result;
    }
    catch (\Exception $e) {
      return [];
    }
  }

  /**
   * Counts entities per bundle and language with one aggregate query.
   *
   * @param string $entityTypeId
   *   The entity type ID.
   * @param \Drupal\Core\Entity\EntityTypeInterface $entityType
   *   The entity type definition.
   * @param string $langcodeKey
   *   The langcode entity key.
   * @param list<string> $langcodes
   *   The configured langcodes the count is restricted to.
   *
   * @return array<string, array<string, int>>|null
   *   Counts keyed by bundle ID ('' without a bundle key) and langcode, or
   *   NULL when the entity type is not stored in SQL tables.
   */
  private function queryLanguageCounts(string $entityTypeId, EntityTypeInterface $entityType, string $langcodeKey, array $langcodes): ?array {
    $bundleKey = $entityType->getKey('bundle');
    $groupKeys = $bundleKey ? ['bundle' => $bundleKey] : [];
    $groupKeys['langcode'] = $langcodeKey;
    $query = $this->buildCountQuery($entityTypeId, $entityType, $groupKeys, ['langcode' => $langcodes]);
    if ($query === NULL) {
      return NULL;
    }

    $counts = [];
    foreach ($query->execute() ?? [] as $row) {
      $bundleId = $bundleKey ? (string) $row->bundle : '';
      $counts[$bundleId][(string) $row->langcode] = (int) $row->entity_count;
    }
    return $counts;
  }

  /**
   * Builds the language distribution of one bundle.
   *
   * @param array<string, int> $bundleCounts
   *   Entity counts keyed by langcode.
   * @param list<string> $langcodes
   *   The configured langcodes, which define the order of the result.
   *
   * @return array<string, array<string, int>>
   *   Counts with total, published and unpublished keys, keyed by langcode;
   *   languages without content are left out.
   */
  private function buildLanguageCounts(array $bundleCounts, array $langcodes): array {
    $result = [];
    foreach ($langcodes as $langcode) {
      $count = $bundleCounts[(string) $langcode] ?? 0;
      if ($count > 0) {
        $result[$langcode] = [
          'total' => $count,
          'published' => $count,
          'unpublished' => 0,
        ];
      }
    }
    return $result;
  }

  /**
   * Builds an aggregate query counting distinct entities per group.
   *
   * Reads the same tables as an entity query would: each field is read from
   * the data table when it is stored there, otherwise from the base table,
   * and the data table is joined to the base table on the entity ID.
   *
   * @param string $entityTypeId
   *   The entity type ID.
   * @param \Drupal\Core\Entity\EntityTypeInterface $entityType
   *   The entity type definition.
   * @param array<string, string> $groupKeys
   *   Field names to group by, keyed by the alias of the selected value.
   * @param array<string, list<string>> $allowedValues
   *   Values a grouped field is restricted to, keyed by its alias.
   *
   * @return \Drupal\Core\Database\Query\SelectInterface|null
   *   The query, or NULL when the entity type is not stored in SQL tables.
   */
  private function buildCountQuery(string $entityTypeId, EntityTypeInterface $entityType, array $groupKeys, array $allowedValues = []): ?SelectInterface {
    $storage = $this->entityTypeManager->getStorage($entityTypeId);
    $baseTable = $entityType->getBaseTable();
    $idKey = $entityType->getKey('id');
    if (!$storage instanceof SqlEntityStorageInterface || !$baseTable || !$idKey) {
      return NULL;
    }

    $dataTable = $entityType->getDataTable();
    $columns = $this->resolveCountColumns($storage, $entityType, $groupKeys);
    if ($columns === NULL) {
      return NULL;
    }

    $query = $this->database->select($baseTable, 'b');
    if (preg_grep('/^d\./', $columns)) {
      $query->join((string) $dataTable, 'd', "[d].[$idKey] = [b].[$idKey]");
    }
    foreach ($columns as $alias => $column) {
      [$tableAlias, $field] = explode('.', $column, 2);
      $query->addField($tableAlias, $field, $alias);
      $query->groupBy($column);
      if (isset($allowedValues[$alias])) {
        $query->condition($column, $allowedValues[$alias], 'IN');
      }
    }
    $query->addExpression("COUNT(DISTINCT [b].[$idKey])", 'entity_count');

    return $query;
  }

  /**
   * Resolves the table column of every field a count query groups by.
   *
   * @param \Drupal\Core\Entity\Sql\SqlEntityStorageInterface $storage
   *   The SQL entity storage.
   * @param \Drupal\Core\Entity\EntityTypeInterface $entityType
   *   The entity type definition.
   * @param array<string, string> $groupKeys
   *   Field names to group by, keyed by the alias of the selected value.
   *
   * @return array<string, string>|null
   *   Columns as "alias.column", keyed by the alias of the selected value, or
   *   NULL when a field cannot be resolved to a column.
   */
  private function resolveCountColumns(SqlEntityStorageInterface $storage, EntityTypeInterface $entityType, array $groupKeys): ?array {
    $baseTable = (string) $entityType->getBaseTable();
    $dataTable = $entityType->getDataTable();
    $tables = $dataTable ? ['d' => $dataTable, 'b' => $baseTable] : ['b' => $baseTable];
    $baseFields = $this->fieldManager->getBaseFieldDefinitions($entityType->id());

    $columns = [];
    foreach ($groupKeys as $alias => $fieldName) {
      $storageDefinition = isset($baseFields[$fieldName]) ? $baseFields[$fieldName]->getFieldStorageDefinition() : NULL;
      $column = $storageDefinition ? $this->findStorageColumn($storage, $storageDefinition, $tables) : NULL;
      if ($column === NULL) {
        return NULL;
      }
      $columns[$alias] = $column;
    }
    return $columns;
  }

  /**
   * Finds the table alias and column a base field is stored in.
   *
   * @param \Drupal\Core\Entity\Sql\SqlEntityStorageInterface $storage
   *   The SQL entity storage.
   * @param \Drupal\Core\Field\FieldStorageDefinitionInterface $storageDefinition
   *   The field storage definition.
   * @param array<string, string> $tables
   *   Table names keyed by alias, in the order they are searched.
   *
   * @return string|null
   *   The column as "alias.column", or NULL when it is not found.
   */
  private function findStorageColumn(SqlEntityStorageInterface $storage, FieldStorageDefinitionInterface $storageDefinition, array $tables): ?string {
    $property = $storageDefinition->getMainPropertyName();
    if ($property === NULL) {
      return NULL;
    }
    $mapping = $storage->getTableMapping();
    $column = $mapping->getFieldColumnName($storageDefinition, $property);
    foreach ($tables as $tableAlias => $table) {
      if (in_array($column, $mapping->getAllColumns($table), TRUE)) {
        return $tableAlias . '.' . $column;
      }
    }
    return NULL;
  }

  /**
   * Counts bundle content with entity queries, for non-SQL storages.
   *
   * @param string $entityTypeId
   *   The entity type ID.
   * @param \Drupal\Core\Entity\EntityTypeInterface $entityType
   *   The entity type definition.
   * @param list<string> $bundleIds
   *   The bundle IDs of the entity type.
   *
   * @return array<string, array<string, int>>
   *   Counts with total, published and unpublished keys, keyed by bundle ID.
   */
  private function getBundleCountsWithEntityQueries(string $entityTypeId, EntityTypeInterface $entityType, array $bundleIds): array {
    $result = [];
    foreach ($bundleIds as $bundleId) {
      try {
        $bundleKey = $entityType->getKey('bundle');
        $statusKey = $entityType->getKey('published');
        $baseFields = $this->fieldManager->getBaseFieldDefinitions($entityTypeId);
        $hasStatus = !empty($statusKey) && isset($baseFields[$statusKey]);
        $storage = $this->entityTypeManager->getStorage($entityTypeId);

        if ($hasStatus && $bundleKey) {
          $published = (int) $storage->getQuery()
            ->accessCheck(FALSE)
            ->condition($bundleKey, $bundleId)
            ->condition($statusKey, 1)
            ->count()
            ->execute();
          $unpublished = (int) $storage->getQuery()
            ->accessCheck(FALSE)
            ->condition($bundleKey, $bundleId)
            ->condition($statusKey, 0)
            ->count()
            ->execute();
          $result[$bundleId] = [
            'total' => $published + $unpublished,
            'published' => $published,
            'unpublished' => $unpublished,
          ];
          continue;
        }

        $query = $storage->getQuery()->accessCheck(FALSE);
        if ($bundleKey) {
          $query->condition($bundleKey, $bundleId);
        }
        $total = (int) $query->count()->execute();
        $result[$bundleId] = ['total' => $total, 'published' => $total, 'unpublished' => 0];
      }
      catch (\Exception $e) {
        $result[$bundleId] = ['total' => 0, 'published' => 0, 'unpublished' => 0];
      }
    }
    return $result;
  }

  /**
   * Counts bundle languages with entity queries, for non-SQL storages.
   *
   * @param string $entityTypeId
   *   The entity type ID.
   * @param \Drupal\Core\Entity\EntityTypeInterface $entityType
   *   The entity type definition.
   * @param list<string> $bundleIds
   *   The bundle IDs of the entity type.
   *
   * @return array<string, array<string, array<string, int>>>
   *   Language counts keyed by bundle ID and langcode.
   */
  private function getBundleLanguageCountsWithEntityQueries(string $entityTypeId, EntityTypeInterface $entityType, array $bundleIds): array {
    $bundleKey = $entityType->getKey('bundle');
    $langcodeKey = (string) $entityType->getKey('langcode');
    $result = [];
    foreach ($bundleIds as $bundleId) {
      $result[$bundleId] = [];
      try {
        $storage = $this->entityTypeManager->getStorage($entityTypeId);
        foreach (array_keys($this->languageManager->getLanguages()) as $langcode) {
          $query = $storage->getQuery()->accessCheck(FALSE);
          if ($bundleKey) {
            $query->condition($bundleKey, $bundleId);
          }
          $count = (int) $query->condition($langcodeKey, $langcode)->count()->execute();
          if ($count > 0) {
            $result[$bundleId][$langcode] = [
              'total' => $count,
              'published' => $count,
              'unpublished' => 0,
            ];
          }
        }
      }
      catch (\Exception $e) {
        $result[$bundleId] = [];
      }
    }
    return $result;
  }

  /**
   * Collect revision data for all entity types.
   *
   * @param array<string, array<string, array<string, mixed>>> $results
   *   The analyzed entity type results.
   */
  protected function collectRevisionData(array $results): void {
    $this->revisionData = [];

    foreach (array_keys($results) as $entityTypeId) {
      $topRevisions = $this->getTopRevisions($entityTypeId);
      if (!empty($topRevisions)) {
        $this->revisionData[$entityTypeId] = $topRevisions;
      }
    }
  }

  /**
   * Get top revision counts per entity type.
   *
   * @param string $entityTypeId
   *   The entity type ID.
   *
   * @return array<int, array<string, mixed>>
   *   Top revision entries.
   */
  protected function getTopRevisions(string $entityTypeId): array {
    $tableInfo = $this->getRevisionTableInfo($entityTypeId);
    if ($tableInfo === NULL) {
      return [];
    }

    $threshold = $this->getRevisionThreshold($entityTypeId);

    // Skip the per-entity scan when the totals prove that no entity reaches
    // the threshold.
    if (isset($this->maxRevisionsPerEntity[$entityTypeId]) && $this->maxRevisionsPerEntity[$entityTypeId] < $threshold) {
      return [];
    }

    return $this->queryTopRevisions($tableInfo, $entityTypeId, $threshold);
  }

  /**
   * Gets revision table info for an entity type, or NULL if not available.
   *
   * @param string $entityTypeId
   *   The entity type ID.
   *
   * @return array{revision_table: string, id_key: string, revision_id_key: string}|null
   *   Array with 'revision_table', 'id_key', 'revision_id_key', or NULL.
   */
  private function getRevisionTableInfo(string $entityTypeId): ?array {
    try {
      $entityType = $this->entityTypeManager->getDefinition($entityTypeId);
    }
    catch (\Exception $e) {
      return NULL;
    }

    if ($entityType === NULL || !$entityType->isRevisionable()) {
      return NULL;
    }

    $revisionTable = $entityType->getRevisionTable() ?: $entityTypeId . '_revision';
    $idKey = $entityType->getKey('id');
    $revisionIdKey = $entityType->getKey('revision');

    if (empty($idKey) || empty($revisionIdKey) || !$this->database->schema()->tableExists($revisionTable)) {
      return NULL;
    }

    return [
      'revision_table' => $revisionTable,
      'id_key' => $idKey,
      'revision_id_key' => $revisionIdKey,
    ];
  }

  /**
   * Gets the revision count threshold for an entity type.
   *
   * @param string $entityTypeId
   *   The entity type ID.
   *
   * @return int
   *   The threshold value.
   */
  private function getRevisionThreshold(string $entityTypeId): int {
    $config = $this->getModuleConfig();
    $thresholds = [
      'node' => (int) ($config->get('revision_threshold_node') ?? 100),
      'paragraph' => (int) ($config->get('revision_threshold_paragraph') ?? 50),
    ];

    return $thresholds[$entityTypeId] ?? 50;
  }

  /**
   * Queries for entities with the most revisions.
   *
   * @param array{revision_table: string, id_key: string, revision_id_key: string} $tableInfo
   *   Table info with revision_table, id_key, revision_id_key.
   * @param string $entityTypeId
   *   The entity type ID.
   * @param int $threshold
   *   The minimum revision count threshold.
   *
   * @return array<int, array<string, mixed>>
   *   Top revision entries.
   */
  private function queryTopRevisions(array $tableInfo, string $entityTypeId, int $threshold): array {
    try {
      $query = $this->database->select($tableInfo['revision_table'], 'r')
        ->fields('r', [$tableInfo['id_key']])
        ->groupBy("r.{$tableInfo['id_key']}")
        ->orderBy('revision_count', 'DESC')
        ->range(0, 20);
      $query->addExpression("COUNT(r.{$tableInfo['revision_id_key']})", 'revision_count');
      $query->having('COUNT(r.' . $tableInfo['revision_id_key'] . ') >= :threshold', [':threshold' => $threshold]);
      $result = $query->execute();

      $topRevisions = [];
      if ($result) {
        foreach ($result as $row) {
          $topRevisions[] = $this->buildRevisionEntry($row, $tableInfo['id_key'], $entityTypeId, $threshold);
        }
      }

      return $topRevisions;
    }
    catch (\Exception $e) {
      return [];
    }
  }

  /**
   * Builds a single revision entry from a database row.
   *
   * @param \stdClass $row
   *   The database result row.
   * @param string $idKey
   *   The entity ID key.
   * @param string $entityTypeId
   *   The entity type ID.
   * @param int $threshold
   *   The revision count threshold.
   *
   * @return array<string, mixed>
   *   The revision entry data.
   */
  private function buildRevisionEntry(\stdClass $row, string $idKey, string $entityTypeId, int $threshold): array {
    $entityId = (int) $row->{$idKey};
    $revisionCount = (int) $row->revision_count;

    $label = $this->plainText($this->t('Entity #@id', ['@id' => $entityId]));
    $bundle = 'unknown';

    try {
      $entity = $this->entityTypeManager
        ->getStorage($entityTypeId)
        ->load($entityId);
      if ($entity) {
        // The report must not reveal titles of content the viewer cannot
        // see, such as unpublished or access-restricted nodes.
        if ($entity->access('view label')) {
          $label = (string) ($entity->label() ?? $label);
        }
        $bundle = $entity->bundle();
      }
    }
    catch (\Exception $e) {
      // Keep defaults.
    }

    return [
      'entity_id' => $entityId,
      'entity_type' => $entityTypeId,
      'label' => $label,
      'bundle' => $bundle,
      'revision_count' => $revisionCount,
      'severity' => $revisionCount > ($threshold * 2) ? 'error' : 'warning',
    ];
  }

  /**
   * Calculate revision table sizes.
   *
   * Queries the database directly for ALL tables containing "revision"
   * in their name. This captures not only the base revision tables
   * (e.g. node_revision, node_field_revision) but also field storage
   * revision tables (e.g. node_revision__body, node_revision__field_*).
   *
   * @return array<string, mixed>
   *   Revision table size data.
   */
  protected function getRevisionTableSizes(): array {
    if ($this->revisionTableData !== NULL) {
      return $this->revisionTableData;
    }

    [$tableDetails, $totalRevisionSize] = $this->queryRevisionTableSizes();

    $this->revisionTableData = [
      'total_size_bytes' => $totalRevisionSize,
      'total_size_mb' => round($totalRevisionSize / 1024 / 1024, 2),
      'tables' => $tableDetails,
    ];

    return $this->revisionTableData;
  }

  /**
   * Queries database for revision table sizes.
   *
   * @return array{array<string, array{size_mb: float, size_bytes: int}>, int}
   *   Two-element array: [table_details, total_size_bytes].
   */
  private function queryRevisionTableSizes(): array {
    $tableDetails = [];
    $totalRevisionSize = 0;

    try {
      if ($this->database->driver() !== 'mysql') {
        return [$tableDetails, $totalRevisionSize];
      }

      // Only this site's tables: other sites may share the database with
      // another table prefix.
      // MySQL 8 returns information_schema columns in upper case unless they
      // are aliased.
      $results = $this->database->query("
        SELECT table_name AS table_name, (data_length + index_length) AS size_bytes
        FROM information_schema.tables
        WHERE table_schema = DATABASE()
        AND table_name LIKE :pattern
        ORDER BY (data_length + index_length) DESC
      ", [':pattern' => $this->database->escapeLike($this->database->getPrefix()) . '%revision%']);

      if (is_iterable($results)) {
        foreach ($results as $row) {
          $sizeBytes = (int) ($row->size_bytes ?? 0);
          $totalRevisionSize += $sizeBytes;
          if ($sizeBytes > 0) {
            $tableDetails[$row->table_name ?? ''] = [
              'size_mb' => round($sizeBytes / 1024 / 1024, 2),
              'size_bytes' => $sizeBytes,
            ];
          }
        }
      }
    }
    catch (\Exception) {
      // Silently fail: revision table sizes are non-critical.
    }

    return [$tableDetails, $totalRevisionSize];
  }

  /**
   * Calculate score for empty bundles.
   *
   * @param array<string, array<string, array<string, mixed>>> $results
   *   The analyzed entity type results.
   *
   * @return array<string, mixed>
   *   Score factor data.
   */
  protected function calculateEmptyBundleScore(array $results): array {
    $config = $this->getModuleConfig();
    $threshold = (int) ($config->get('empty_bundle_threshold') ?? 1);

    $totalBundles = 0;
    $emptyBundles = 0;

    foreach ($results as $entityTypeId => $bundles) {
      foreach ($bundles as $bundleId => $data) {
        if ($this->isBundleAllowedEmpty((string) $entityTypeId, (string) $bundleId)) {
          continue;
        }
        $totalBundles++;
        $count = $data['counts']['total'] ?? 0;

        if ($count < $threshold) {
          $emptyBundles++;
        }
      }
    }

    $score = $totalBundles > 0
      ? max(0, (int) round(100 - (($emptyBundles / $totalBundles) * 100)))
      : 100;

    return [
      'score' => $score,
      'weight' => self::SCORE_WEIGHTS['empty_bundles'],
      'label' => (string) $this->t('Empty Bundles'),
      'description' => $this->plainText($this->t('@count of @total bundles have no content', [
        '@count' => $emptyBundles,
        '@total' => $totalBundles,
      ])),
    ];
  }

  /**
   * Calculate score for bundles with only unpublished content.
   *
   * @param array<string, array<string, array<string, mixed>>> $results
   *   The analyzed entity type results.
   *
   * @return array<string, mixed>
   *   Score factor data.
   */
  protected function calculateUnpublishedBundleScore(array $results): array {
    [$totalBundles, $unpublishedBundles] = $this->countUnpublishedOnlyBundles($results);

    $score = $totalBundles > 0
      ? max(0, (int) round(100 - (($unpublishedBundles / $totalBundles) * 50)))
      : 100;

    return [
      'score' => $score,
      'weight' => self::SCORE_WEIGHTS['unpublished_bundles'],
      'label' => (string) $this->t('Unpublished-Only Bundles'),
      'description' => $this->plainText($this->t('@count bundles have only unpublished content', [
        '@count' => $unpublishedBundles,
      ])),
    ];
  }

  /**
   * Counts total bundles and those with only unpublished content.
   *
   * @param array<string, array<string, array<string, mixed>>> $results
   *   The analyzed entity type results.
   *
   * @return array{int, int}
   *   Two-element array: [total_bundles, unpublished_only_bundles].
   */
  private function countUnpublishedOnlyBundles(array $results): array {
    $total = 0;
    $unpublished = 0;

    foreach ($results as $bundles) {
      foreach ($bundles as $data) {
        $total++;
        if ($this->isBundleUnpublishedOnly($data['counts'] ?? [])) {
          $unpublished++;
        }
      }
    }

    return [$total, $unpublished];
  }

  /**
   * Checks if a bundle has only unpublished content.
   *
   * @param array<string, int> $counts
   *   Content counts with total, published, unpublished keys.
   *
   * @return bool
   *   TRUE if the bundle has content but all is unpublished.
   */
  private function isBundleUnpublishedOnly(array $counts): bool {
    $total = $counts['total'] ?? 0;
    $published = $counts['published'] ?? 0;
    $unpublished = $counts['unpublished'] ?? 0;

    return $total > 0 && $published === 0 && $unpublished > 0;
  }

  /**
   * Calculate score for revision bloat.
   *
   * @return array<string, mixed>
   *   Score factor data.
   */
  protected function calculateRevisionBloatScore(): array {
    $totalBloated = 0;

    foreach ($this->revisionData as $topRevisions) {
      $totalBloated += count($topRevisions);
    }

    $score = $totalBloated === 0 ? 100 : max(0, 100 - ($totalBloated * 5));

    return [
      'score' => $score,
      'weight' => self::SCORE_WEIGHTS['revision_bloat'],
      'label' => (string) $this->t('Revision Bloat'),
      'description' => $this->plainText($this->t('@count entities exceed revision thresholds', [
        '@count' => $totalBloated,
      ])),
    ];
  }

  /**
   * Calculate revision table size score.
   *
   * @return array<string, mixed>
   *   Score factor data.
   */
  protected function calculateRevisionTableSizeScore(): array {
    $config = $this->getModuleConfig();
    $thresholdMb = (int) ($config->get('revision_table_size_threshold_mb') ?? 100);

    $sizeData = $this->getRevisionTableSizes();
    $totalRevisionSizeMb = $sizeData['total_size_mb'];

    if ($totalRevisionSizeMb < $thresholdMb) {
      $score = 100;
    }
    elseif ($totalRevisionSizeMb < ($thresholdMb * 2)) {
      $score = 70;
    }
    else {
      $score = 40;
    }

    return [
      'score' => $score,
      'weight' => self::SCORE_WEIGHTS['revision_table_size'],
      'label' => (string) $this->t('Revision Table Size'),
      'description' => $this->plainText($this->t('Revision tables: @size MB (threshold: @threshold MB)', [
        '@size' => $totalRevisionSizeMb,
        '@threshold' => $thresholdMb,
      ])),
    ];
  }

  /**
   * Calculate score for translation coverage.
   *
   * @param array<string, array<string, array<string, mixed>>> $results
   *   The analyzed entity type results.
   *
   * @return array<string, mixed>
   *   Score factor data.
   */
  protected function calculateTranslationCoverageScore(array $results): array {
    $languages = $this->languageManager->getLanguages();
    if (count($languages) <= 1) {
      return [
        'score' => 100,
        'weight' => self::SCORE_WEIGHTS['translation_coverage'],
        'label' => (string) $this->t('Translation Coverage'),
        'description' => (string) $this->t('Site is not multilingual'),
      ];
    }

    $minPercentage = $this->getMinTranslationPercentage();
    $defaultLang = $this->languageManager->getDefaultLanguage()->getId();

    [$totalBundles, $incompleteBundles] = $this->countIncompleteBundles($results, $defaultLang, $minPercentage);

    $score = $totalBundles > 0
      ? max(0, (int) round(100 - (($incompleteBundles / $totalBundles) * 100)))
      : 100;

    return [
      'score' => $score,
      'weight' => self::SCORE_WEIGHTS['translation_coverage'],
      'label' => (string) $this->t('Translation Coverage'),
      'description' => $this->plainText($this->t('@count of @total bundles have incomplete translations', [
        '@count' => $incompleteBundles,
        '@total' => $totalBundles,
      ])),
    ];
  }

  /**
   * Count bundles with incomplete translations.
   *
   * @param array<string, array<string, array<string, mixed>>> $results
   *   The analyzed entity type results.
   * @param string $defaultLang
   *   The default language code.
   * @param float $minPercentage
   *   The minimum required translation percentage.
   *
   * @return array{int, int}
   *   Array of [totalBundles, incompleteBundles].
   */
  private function countIncompleteBundles(array $results, string $defaultLang, float $minPercentage): array {
    $totalBundles = 0;
    $incompleteBundles = 0;

    foreach ($results as $bundles) {
      foreach ($bundles as $data) {
        if (empty($data['language_counts'])) {
          continue;
        }

        $defaultCount = $data['language_counts'][$defaultLang]['total'] ?? 0;
        if ($defaultCount === 0) {
          continue;
        }

        $totalBundles++;
        if ($this->hasMissingTranslations($data['language_counts'], $defaultLang, $defaultCount, $minPercentage)) {
          $incompleteBundles++;
        }
      }
    }

    return [$totalBundles, $incompleteBundles];
  }

  /**
   * Check if a bundle has any language below the minimum translation threshold.
   *
   * @param array<string, array<string, int>> $languageCounts
   *   The language counts for the bundle.
   * @param string $defaultLang
   *   The default language code.
   * @param int $defaultCount
   *   The total count in the default language.
   * @param float $minPercentage
   *   The minimum required translation percentage.
   *
   * @return bool
   *   TRUE if translations are missing.
   */
  private function hasMissingTranslations(array $languageCounts, string $defaultLang, int $defaultCount, float $minPercentage): bool {
    foreach ($languageCounts as $langcode => $counts) {
      if ($langcode === $defaultLang) {
        continue;
      }

      $percentage = ($counts['total'] / $defaultCount) * 100;
      if ($percentage < $minPercentage) {
        return TRUE;
      }
    }

    return FALSE;
  }

  /**
   * Build the content inventory file data.
   *
   * @param array<string, array<string, array<string, mixed>>> $results
   *   The analyzed entity type results.
   *
   * @return array<string, mixed>
   *   File data with summary and results.
   */
  protected function buildContentInventoryFile(array $results): array {
    $items = [];
    $errors = 0;
    $warnings = 0;
    $config = $this->getModuleConfig();
    $threshold = (int) ($config->get('empty_bundle_threshold') ?? 1);

    foreach ($results as $entityTypeId => $bundles) {
      foreach ($bundles as $bundleId => $data) {
        $issue = $this->checkBundleInventoryIssue($entityTypeId, $bundleId, $data, $threshold);
        if ($issue !== NULL) {
          $items[] = $issue['item'];
          match ($issue['severity']) {
            'error' => $errors++,
            'warning' => $warnings++,
            default => NULL,
          };
        }
      }
    }

    $file = $this->createResult($items, $errors, $warnings, 0);
    $file['entity_data'] = $results;

    return $file;
  }

  /**
   * Checks a single bundle for content inventory issues.
   *
   * @param string $entityTypeId
   *   The entity type ID.
   * @param string $bundleId
   *   The bundle ID.
   * @param array<string, mixed> $data
   *   The bundle data with counts and label.
   * @param int $threshold
   *   The empty bundle threshold.
   *
   * @return array{severity: string, item: array<string, mixed>}|null
   *   Issue data with 'item' and 'severity', or NULL if no issue.
   */
  private function checkBundleInventoryIssue(string $entityTypeId, string $bundleId, array $data, int $threshold): ?array {
    $count = $data['counts']['total'] ?? 0;

    if ($count < $threshold) {
      $item = $this->createResultItem(
        'warning',
        'BUNDLE_EMPTY',
        $this->t('@bundle has no content (@count items)', [
          '@bundle' => $data['label'],
          '@count' => $count,
        ]),
        [
          'entity_type' => $entityTypeId,
          'bundle' => $bundleId,
          'bundle_label' => (string) ($data['label'] ?? ''),
          'count' => $count,
        ]
      );
      if ($this->isBundleAllowedEmpty($entityTypeId, $bundleId)) {
        return [
          'severity' => 'info',
          'item' => $this->acknowledgeResultItem($item, (string) $this->t('allowed to be empty in the Entity audit settings')),
        ];
      }
      return ['severity' => 'warning', 'item' => $item];
    }

    $published = $data['counts']['published'] ?? 0;
    $unpublished = $data['counts']['unpublished'] ?? 0;

    if ($published === 0 && $unpublished > 0) {
      return [
        'severity' => 'warning',
        'item' => $this->createResultItem(
          'warning',
          'BUNDLE_ALL_UNPUBLISHED',
          $this->t('@bundle has @count items but all are unpublished', [
            '@bundle' => $data['label'],
            '@count' => $count,
          ]),
          [
            'entity_type' => $entityTypeId,
            'bundle' => $bundleId,
            'bundle_label' => (string) ($data['label'] ?? ''),
            'total' => $count,
            'unpublished' => $unpublished,
          ]
        ),
      ];
    }

    return NULL;
  }

  /**
   * Build the revision analysis file data.
   *
   * @return array<string, mixed>
   *   File data with summary and results.
   */
  protected function buildRevisionAnalysisFile(): array {
    $items = [];
    $errors = 0;
    $warnings = 0;

    foreach ($this->revisionData as $entityTypeId => $topRevisions) {
      foreach ($topRevisions as $revision) {
        $severity = $revision['severity'] ?? 'warning';
        if ($severity === 'error') {
          $errors++;
        }
        else {
          $warnings++;
        }
        $items[] = $this->createResultItem(
          $severity,
          'REVISION_EXCESSIVE',
          $this->t('@label has @count revisions', [
            '@label' => $revision['label'],
            '@count' => $revision['revision_count'],
          ]),
          [
            'entity_type' => $entityTypeId,
            'entity_id' => $revision['entity_id'],
            'label' => $revision['label'],
            'bundle' => $revision['bundle'],
            'revision_count' => $revision['revision_count'],
          ]
        );
      }
    }

    $file = $this->createResult($items, $errors, $warnings, 0);
    $file['revision_data'] = $this->revisionData;
    $file['table_sizes'] = $this->getRevisionTableSizes();

    return $file;
  }

  /**
   * Build the translation coverage file data.
   *
   * @param array<string, array<string, array<string, mixed>>> $results
   *   The analyzed entity type results.
   *
   * @return array<string, mixed>
   *   File data with summary and results.
   */
  protected function buildTranslationCoverageFile(array $results): array {
    $languages = $this->languageManager->getLanguages();
    if (count($languages) <= 1) {
      return $this->createResult([], 0, 0, 0);
    }

    $minPercentage = $this->getMinTranslationPercentage();
    $defaultLang = $this->languageManager->getDefaultLanguage()->getId();

    $coverageResult = $this->collectTranslationCoverageItems(
      $results,
      $defaultLang,
      $minPercentage
    );

    $file = $this->createResult(
      $coverageResult['items'],
      $coverageResult['errors'],
      $coverageResult['warnings'],
      0
    );
    $file['entity_data'] = $results;

    return $file;
  }

  /**
   * Collects translation coverage items for all bundles.
   *
   * @param array<string, array<string, array<string, mixed>>> $results
   *   The analyzed entity type results.
   * @param string $defaultLang
   *   The default language code.
   * @param int $minPercentage
   *   The minimum translation percentage threshold.
   *
   * @return array<string, mixed>
   *   Array with 'items', 'errors', and 'warnings' keys.
   */
  private function collectTranslationCoverageItems(
    array $results,
    string $defaultLang,
    int $minPercentage,
  ): array {
    $items = [];
    $errors = 0;
    $warnings = 0;

    foreach ($results as $entityTypeId => $bundles) {
      foreach ($bundles as $bundleId => $data) {
        $bundleResult = $this->processBundleTranslationCoverage(
          $entityTypeId,
          $bundleId,
          $data,
          $defaultLang,
          $minPercentage
        );

        $items = array_merge($items, $bundleResult['items']);
        $errors += $bundleResult['errors'];
        $warnings += $bundleResult['warnings'];
      }
    }

    return [
      'items' => $items,
      'errors' => $errors,
      'warnings' => $warnings,
    ];
  }

  /**
   * Processes translation coverage for a single bundle.
   *
   * @param string $entityTypeId
   *   The entity type ID.
   * @param string $bundleId
   *   The bundle ID.
   * @param array<string, mixed> $data
   *   The bundle data with language counts.
   * @param string $defaultLang
   *   The default language code.
   * @param int $minPercentage
   *   The minimum translation percentage threshold.
   *
   * @return array<string, mixed>
   *   Array with 'items', 'errors', and 'warnings' keys.
   */
  private function processBundleTranslationCoverage(
    string $entityTypeId,
    string $bundleId,
    array $data,
    string $defaultLang,
    int $minPercentage,
  ): array {
    $emptyResult = ['items' => [], 'errors' => 0, 'warnings' => 0];

    if (empty($data['language_counts'])) {
      return $emptyResult;
    }

    $defaultCount = $data['language_counts'][$defaultLang]['total'] ?? 0;
    if ($defaultCount === 0) {
      return $emptyResult;
    }

    return $this->checkLanguagesCoverage(
      $entityTypeId, $bundleId, $data, $defaultLang, $defaultCount, $minPercentage
    );
  }

  /**
   * Checks translation coverage for all non-default languages.
   *
   * @param string $entityTypeId
   *   The entity type ID.
   * @param string $bundleId
   *   The bundle ID.
   * @param array<string, mixed> $data
   *   The bundle data with language_counts and label.
   * @param string $defaultLang
   *   The default language code.
   * @param int $defaultCount
   *   The default language content count.
   * @param int $minPercentage
   *   The minimum translation percentage threshold.
   *
   * @return array{items: list<array<string, mixed>>, errors: int, warnings: int}
   *   Array with 'items', 'errors', and 'warnings' keys.
   */
  private function checkLanguagesCoverage(
    string $entityTypeId,
    string $bundleId,
    array $data,
    string $defaultLang,
    int $defaultCount,
    int $minPercentage,
  ): array {
    $items = [];
    $errors = 0;
    $warnings = 0;

    foreach ($data['language_counts'] as $langcode => $counts) {
      if ($langcode === $defaultLang) {
        continue;
      }

      $itemResult = $this->processLanguageCoverage(
        $entityTypeId, $bundleId, (string) ($data['label'] ?? $bundleId),
        $langcode, $counts, $defaultCount, $minPercentage
      );

      if ($itemResult === NULL) {
        continue;
      }

      $items[] = $itemResult['item'];
      $itemResult['severity'] === 'error' ? $errors++ : $warnings++;
    }

    return ['items' => $items, 'errors' => $errors, 'warnings' => $warnings];
  }

  /**
   * Processes coverage check for a single language.
   *
   * @param string $entityTypeId
   *   The entity type ID.
   * @param string $bundleId
   *   The bundle ID.
   * @param string $bundleLabel
   *   The bundle label.
   * @param string $langcode
   *   The language code.
   * @param array<string, mixed> $counts
   *   The language count data.
   * @param int $defaultCount
   *   The default language content count.
   * @param int $minPercentage
   *   The minimum translation percentage threshold.
   *
   * @return array<string, mixed>|null
   *   Result array with 'item' and 'severity', or null if no issue.
   */
  private function processLanguageCoverage(
    string $entityTypeId,
    string $bundleId,
    string $bundleLabel,
    string $langcode,
    array $counts,
    int $defaultCount,
    int $minPercentage,
  ): ?array {
    $percentage = round(($counts['total'] / $defaultCount) * 100, 1);

    if ($percentage >= $minPercentage) {
      return NULL;
    }

    $severity = $percentage < 50 ? 'error' : 'warning';

    $item = $this->createResultItem(
      $severity,
      'TRANSLATION_INCOMPLETE',
      $this->t('@bundle: @lang has @percentage% coverage (@count of @total)', [
        '@bundle' => $bundleLabel,
        '@lang' => $langcode,
        '@percentage' => $percentage,
        '@count' => $counts['total'],
        '@total' => $defaultCount,
      ]),
      [
        'entity_type' => $entityTypeId,
        'bundle' => $bundleId,
        'bundle_label' => $bundleLabel,
        'language' => $langcode,
        'percentage' => $percentage,
        'count' => $counts['total'],
        'default_count' => $defaultCount,
      ]
    );

    return [
      'item' => $item,
      'severity' => $severity,
    ];
  }

  /**
   * Returns custom filter configuration for entity content checks.
   *
   * @return array<string, array<string, mixed>>
   *   The filter configuration array.
   */
  protected function getEntityCustomFilters(): array {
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
   * Build the content inventory check content.
   *
   * @param array<string, mixed> $files
   *   The files data.
   *
   * @return array<string, mixed>
   *   Render array.
   */
  protected function buildContentInventoryContent(array $files): array {
    $inventoryData = $files['content_inventory'] ?? [];

    return $this->ui->buildIssueListFromResults(
      $inventoryData['results'] ?? [],
      (string) $this->t('All bundles have published content. No issues detected.'),
      fn(array $item, $ui): array => $this->buildContentInventoryIssueItem($item, $ui),
      $this->getEntityCustomFilters()
    );
  }

  /**
   * Build a single content inventory issue item.
   *
   * @param array<string, mixed> $item
   *   The result item data.
   * @param \Drupal\audit\Service\AuditComponentBuilder $ui
   *   The UI component builder.
   *
   * @return array<string, mixed>
   *   The formatted issue item.
   */
  private function buildContentInventoryIssueItem(array $item, $ui): array {
    $details = $item['details'] ?? [];
    $entityType = $details['entity_type'] ?? '';
    $bundle = $details['bundle'] ?? '';
    $bundleLabel = (string) ($details['bundle_label'] ?? '');

    $description = $this->buildContentInventoryDescription($entityType, $bundleLabel, $bundle, $item['code'] ?? '');

    return [
      'severity' => $ui->normalizeSeverity($item['severity'] ?? 'warning'),
      'code' => $item['code'] ?? 'UNKNOWN',
      'file' => $entityType . ' / ' . $bundle,
      'label' => $bundleLabel,
      'description' => ['#markup' => $description],
      'tags' => ['content', 'volume'],
      'custom_data' => [
        'entity-type' => $entityType,
        'bundle' => $bundle,
      ],
    ];
  }

  /**
   * Build the description HTML for a content inventory issue.
   *
   * @param string $entityType
   *   The entity type machine name.
   * @param string $bundleLabel
   *   The bundle human-readable label.
   * @param string $bundle
   *   The bundle machine name.
   * @param string $code
   *   The issue code.
   *
   * @return string
   *   The HTML description.
   */
  private function buildContentInventoryDescription(string $entityType, string $bundleLabel, string $bundle, string $code): string {
    $description = '<p><strong>' . (string) $this->t('Details:') . '</strong></p>'
      . '<ul>'
      . '<li><strong>' . (string) $this->t('Entity Type:') . '</strong> ' . Html::escape($entityType) . '</li>'
      . '<li><strong>' . (string) $this->t('Bundle:') . '</strong> ' . Html::escape($bundleLabel) . ' (' . Html::escape($bundle) . ')</li>'
      . '</ul>';

    if ($code === 'BUNDLE_EMPTY') {
      $description .= '<p>' . (string) $this->t('Consider removing this bundle if it is not needed, or create content to validate the configuration.') . '</p>';
    }
    else {
      $description .= '<p>' . (string) $this->t('All content in this bundle is unpublished. Review whether content should be published or the bundle removed.') . '</p>';
    }

    return $description;
  }

  /**
   * Build the revision analysis check content.
   *
   * @param array<string, mixed> $files
   *   The files data.
   *
   * @return array<string, mixed>
   *   Render array.
   */
  protected function buildRevisionAnalysisContent(array $files): array {
    $revisionData = $files['revision_analysis'] ?? [];

    return $this->ui->buildIssueListFromResults(
      $revisionData['results'] ?? [],
      (string) $this->t('No revision bloat detected. All entities are within the configured thresholds.'),
      fn(array $item, $ui): array => $this->buildRevisionAnalysisIssueItem($item, $ui),
      $this->getEntityCustomFilters()
    );
  }

  /**
   * Build a single revision analysis issue item.
   *
   * @param array<string, mixed> $item
   *   The result item data.
   * @param \Drupal\audit\Service\AuditComponentBuilder $ui
   *   The UI component builder.
   *
   * @return array<string, mixed>
   *   The formatted issue item.
   */
  private function buildRevisionAnalysisIssueItem(array $item, $ui): array {
    $details = $item['details'] ?? [];
    $entityType = $details['entity_type'] ?? '';
    $bundle = $details['bundle'] ?? '';
    $label = $details['label'] ?? '';
    $revisionCount = (int) ($details['revision_count'] ?? 0);
    $entityId = $details['entity_id'] ?? '';

    $description = '<p><strong>' . (string) $this->t('Details:') . '</strong></p>'
      . '<ul>'
      . '<li><strong>' . (string) $this->t('Entity Type:') . '</strong> ' . Html::escape((string) $entityType) . '</li>'
      . '<li><strong>' . (string) $this->t('Bundle:') . '</strong> ' . Html::escape((string) $bundle) . '</li>'
      . '<li><strong>' . (string) $this->t('Entity ID:') . '</strong> ' . Html::escape((string) $entityId) . '</li>'
      . '<li><strong>' . (string) $this->t('Revision Count:') . '</strong> ' . number_format($revisionCount) . '</li>'
      . '</ul>'
      . '<p>' . (string) $this->t('Consider purging old revisions to reduce database size and improve performance. Use the Entity Revision Cleanup module or a custom Drush command.') . '</p>';

    return [
      'severity' => $ui->normalizeSeverity($item['severity'] ?? 'warning'),
      'code' => $item['code'] ?? 'REVISION_EXCESSIVE',
      'file' => $entityType . ' / ' . $bundle,
      'label' => $this->t('@label (@count revisions)', [
        '@label' => $label,
        '@count' => number_format($revisionCount),
      ]),
      'description' => ['#markup' => $description],
      'tags' => ['revision', 'performance'],
      'custom_data' => [
        'entity-type' => $entityType,
        'bundle' => $bundle,
      ],
    ];
  }

  /**
   * Build the translation coverage check content.
   *
   * @param array<string, mixed> $files
   *   The files data.
   *
   * @return array<string, mixed>
   *   Render array.
   */
  protected function buildTranslationCoverageContent(array $files): array {
    $translationData = $files['translation_coverage'] ?? [];
    $languages = $this->languageManager->getLanguages();

    if (count($languages) <= 1) {
      return $this->buildSingleLanguageMessage();
    }

    $results = $translationData['results'] ?? [];
    if (empty($results)) {
      return $this->buildFullCoverageMessage();
    }

    return $this->ui->buildIssueListFromResults(
      $results,
      (string) $this->t('All bundles meet the minimum translation coverage.'),
      fn(array $item, $ui): array => $this->buildTranslationIssueItem($item, $ui),
      $this->getEntityCustomFilters()
    );
  }

  /**
   * Builds message for single language sites.
   *
   * @return array<string, mixed>
   *   Render array with message.
   */
  private function buildSingleLanguageMessage(): array {
    return [
      '#type' => 'container',
      'message' => $this->ui->message(
        (string) $this->t('This site is not configured for multilingual content.'),
        'info'
      ),
    ];
  }

  /**
   * Builds message when all bundles have full coverage.
   *
   * @return array<string, mixed>
   *   Render array with success message.
   */
  private function buildFullCoverageMessage(): array {
    return [
      '#type' => 'container',
      'message' => $this->ui->message(
        (string) $this->t('All translatable bundles meet the minimum translation coverage.'),
        'success'
      ),
    ];
  }

  /**
   * Builds a translation issue item for the issue list.
   *
   * @param array<string, mixed> $item
   *   The result item.
   * @param mixed $ui
   *   The UI component builder.
   *
   * @return array<string, mixed>
   *   The issue item render array.
   */
  private function buildTranslationIssueItem(array $item, $ui): array {
    $details = $item['details'] ?? [];
    $entityType = $details['entity_type'] ?? '';
    $bundle = $details['bundle'] ?? '';
    $bundleLabel = (string) ($details['bundle_label'] ?? '');
    $language = $details['language'] ?? '';
    $percentage = $details['percentage'] ?? 0;

    $description = $this->buildTranslationIssueDescription(
      $entityType,
      $bundleLabel,
      $language,
      $percentage
    );

    return [
      'severity' => $ui->normalizeSeverity($item['severity'] ?? 'warning'),
      'code' => $item['code'] ?? 'TRANSLATION_INCOMPLETE',
      'file' => $entityType . ' / ' . $bundle,
      'label' => $bundleLabel . ' (' . $language . ')',
      'description' => ['#markup' => $description],
      'tags' => ['translation', 'i18n'],
      'custom_data' => [
        'entity-type' => $entityType,
        'bundle' => $bundle,
      ],
    ];
  }

  /**
   * Builds the description HTML for a translation issue.
   *
   * @param string $entityType
   *   The entity type ID.
   * @param string $bundleLabel
   *   The bundle label.
   * @param string $language
   *   The language code.
   * @param float $percentage
   *   The translation percentage.
   *
   * @return string
   *   The HTML description.
   */
  private function buildTranslationIssueDescription(
    string $entityType,
    string $bundleLabel,
    string $language,
    float $percentage,
  ): string {
    return '<p><strong>' . (string) $this->t('Details:') . '</strong></p>'
      . '<ul>'
      . '<li><strong>' . (string) $this->t('Entity Type:') . '</strong> ' . Html::escape($entityType) . '</li>'
      . '<li><strong>' . (string) $this->t('Bundle:') . '</strong> ' . Html::escape($bundleLabel) . '</li>'
      . '<li><strong>' . (string) $this->t('Language:') . '</strong> ' . Html::escape($language) . '</li>'
      . '<li><strong>' . (string) $this->t('Coverage:') . '</strong> ' . $percentage . '%</li>'
      . '</ul>'
      . '<p>' . (string) $this->t('Translate the remaining content to improve coverage, or adjust the minimum threshold in settings.') . '</p>';
  }

  /**
   * Collect total revision counts per entity type and bundle.
   *
   * @param array<string, \Drupal\Core\Entity\EntityTypeInterface> $contentEntityTypes
   *   The content entity types.
   */
  protected function collectRevisionCountsByBundle(array $contentEntityTypes): void {
    $this->revisionCountsByBundle = [];
    $this->maxRevisionsPerEntity = [];

    foreach ($contentEntityTypes as $entityTypeId => $entityType) {
      $this->collectEntityTypeRevisionCounts($entityTypeId, $entityType);
    }
  }

  /**
   * Collects revision counts for a single entity type.
   *
   * @param string $entityTypeId
   *   The entity type ID.
   * @param \Drupal\Core\Entity\EntityTypeInterface $entityType
   *   The entity type definition.
   */
  private function collectEntityTypeRevisionCounts(string $entityTypeId, $entityType): void {
    if (!$entityType->isRevisionable()) {
      return;
    }

    $revisionTable = $entityType->getRevisionTable() ?: $entityTypeId . '_revision';
    $idKey = $entityType->getKey('id');
    $revisionIdKey = $entityType->getKey('revision');

    if (empty($idKey) || empty($revisionIdKey) || !$this->database->schema()->tableExists($revisionTable)) {
      return;
    }

    $baseTable = $entityType->getBaseTable() ?: $entityTypeId;
    if (!$this->database->schema()->tableExists($baseTable)) {
      return;
    }

    $bundleKey = $entityType->getKey('bundle');

    try {
      $this->queryRevisionCountsByBundle($entityTypeId, $revisionTable, $baseTable, $idKey, $revisionIdKey, $bundleKey);
    }
    catch (\Exception) {
      // Silently skip on error.
    }
  }

  /**
   * Queries revision counts grouped by bundle for an entity type.
   *
   * @param string $entityTypeId
   *   The entity type ID.
   * @param string $revisionTable
   *   The revision table name.
   * @param string $baseTable
   *   The base table name.
   * @param string $idKey
   *   The entity ID key.
   * @param string $revisionIdKey
   *   The revision ID key.
   * @param string|false $bundleKey
   *   The bundle key, or FALSE if no bundle.
   */
  private function queryRevisionCountsByBundle(string $entityTypeId, string $revisionTable, string $baseTable, string $idKey, string $revisionIdKey, string|false $bundleKey): void {
    // One scan of the revision table gives the revision totals per bundle
    // and, with the number of entities per bundle, the highest revision
    // count a single entity can have. Revisions of entities without a base
    // row are grouped under a NULL bundle: they are not part of any bundle
    // total, but they can still exceed the threshold.
    $query = $this->database->select($revisionTable, 'r');
    if ($bundleKey) {
      $query->leftJoin($baseTable, 'b', "[r].[$idKey] = [b].[$idKey]");
      $query->addField('b', $bundleKey, 'bundle');
      $query->groupBy("b.{$bundleKey}");
    }
    $query->addExpression("COUNT([r].[$revisionIdKey])", 'revision_count');
    $query->addExpression("COUNT(DISTINCT [r].[$idKey])", 'entity_count');
    $result = $query->execute();
    if (!$result) {
      return;
    }

    $maxPerEntity = 0;
    foreach ($result as $row) {
      $revisionCount = (int) $row->revision_count;
      $entityCount = (int) $row->entity_count;
      if ($entityCount > 0) {
        $maxPerEntity = max($maxPerEntity, $revisionCount - $entityCount + 1);
      }
      if (!$bundleKey) {
        $this->revisionCountsByBundle[$entityTypeId][$entityTypeId] = $revisionCount;
      }
      elseif ($row->bundle !== NULL) {
        $this->revisionCountsByBundle[$entityTypeId][(string) $row->bundle] = $revisionCount;
      }
    }
    $this->maxRevisionsPerEntity[$entityTypeId] = $maxPerEntity;
  }

  /**
   * Build the entity summary file data.
   *
   * @param array<string, array<string, array<string, mixed>>> $results
   *   The analyzed entity type results.
   *
   * @return array<string, mixed>
   *   File data with entity summary information.
   */
  protected function buildEntitySummaryFile(array $results): array {
    $contentEntityTypes = $this->getContentEntityTypes();
    $entitySummary = [];
    $totals = $this->createEmptyTotals();

    foreach ($results as $entityTypeId => $bundles) {
      $entityTypeSummary = $this->buildEntityTypeSummary(
        $entityTypeId,
        $bundles,
        $contentEntityTypes[$entityTypeId] ?? NULL,
        $totals
      );
      $entitySummary[$entityTypeId] = $entityTypeSummary;
      $totals['entity_types']++;
    }

    $file = $this->createResult([], 0, 0, 0);
    $file['entity_summary'] = $entitySummary;
    $file['totals'] = $totals;

    return $file;
  }

  /**
   * Creates the initial empty totals array.
   *
   * @return array<string, int>
   *   The empty totals array.
   */
  private function createEmptyTotals(): array {
    return [
      'entity_types' => 0,
      'bundles' => 0,
      'total_items' => 0,
      'published' => 0,
      'unpublished' => 0,
      'revisions' => 0,
    ];
  }

  /**
   * Builds the summary for a single entity type.
   *
   * @param string $entityTypeId
   *   The entity type ID.
   * @param array<string, array<string, mixed>> $bundles
   *   The bundle data.
   * @param \Drupal\Core\Entity\EntityTypeInterface|null $entityType
   *   The entity type definition, or NULL if not found.
   * @param array<string, int|float> &$totals
   *   The totals array (passed by reference, updated in place).
   *
   * @return array<string, mixed>
   *   The entity type summary.
   */
  private function buildEntityTypeSummary(string $entityTypeId, array $bundles, $entityType, array &$totals): array {
    $entityTypeSummary = [
      'label' => $entityType ? (string) $entityType->getLabel() : $entityTypeId,
      'is_revisionable' => $entityType && $entityType->isRevisionable(),
      'bundles' => [],
      'totals' => ['total' => 0, 'published' => 0, 'unpublished' => 0, 'revisions' => 0],
    ];

    foreach ($bundles as $bundleId => $data) {
      $bundleData = $this->buildBundleSummary($entityTypeId, $bundleId, $data);
      $entityTypeSummary['bundles'][$bundleId] = $bundleData;
      $this->accumulateBundleTotals($entityTypeSummary['totals'], $totals, $bundleData);
    }

    return $entityTypeSummary;
  }

  /**
   * Build summary data for a single bundle.
   *
   * @param string $entityTypeId
   *   The entity type ID.
   * @param string $bundleId
   *   The bundle ID.
   * @param array<string, mixed> $data
   *   The bundle data including counts and label.
   *
   * @return array<string, mixed>
   *   The bundle summary with total, published, unpublished, and revisions.
   */
  private function buildBundleSummary(string $entityTypeId, string $bundleId, array $data): array {
    $counts = $data['counts'] ?? [];
    return [
      'label' => $data['label'] ?? $bundleId,
      'total' => $counts['total'] ?? 0,
      'published' => $counts['published'] ?? 0,
      'unpublished' => $counts['unpublished'] ?? 0,
      'revisions' => $this->revisionCountsByBundle[$entityTypeId][$bundleId] ?? 0,
    ];
  }

  /**
   * Accumulate bundle totals into entity type and global totals.
   *
   * @param array<string, int|float> $entityTypeTotals
   *   The entity type totals to update (by reference via parent array).
   * @param array<string, int|float> $globalTotals
   *   The global totals to update.
   * @param array<string, mixed> $bundleData
   *   The bundle summary data.
   */
  private function accumulateBundleTotals(array &$entityTypeTotals, array &$globalTotals, array $bundleData): void {
    $entityTypeTotals['total'] += $bundleData['total'];
    $entityTypeTotals['published'] += $bundleData['published'];
    $entityTypeTotals['unpublished'] += $bundleData['unpublished'];
    $entityTypeTotals['revisions'] += $bundleData['revisions'];

    $globalTotals['bundles']++;
    $globalTotals['total_items'] += $bundleData['total'];
    $globalTotals['published'] += $bundleData['published'];
    $globalTotals['unpublished'] += $bundleData['unpublished'];
    $globalTotals['revisions'] += $bundleData['revisions'];
  }

  /**
   * Build the revision table sizes file data.
   *
   * @return array<string, mixed>
   *   File data with revision table size information.
   */
  protected function buildRevisionTableSizesFile(): array {
    $tableSizes = $this->getRevisionTableSizes();
    $file = $this->createResult([], 0, 0, 0);
    $file['table_sizes'] = $tableSizes;

    return $file;
  }

  /**
   * Build the entity summary check content.
   *
   * Displays an overview table of entity types and a detailed breakdown
   * per entity type with bundles, published/unpublished counts, and revisions.
   *
   * @param array<string, mixed> $files
   *   The files data.
   *
   * @return array<string, mixed>
   *   Render array.
   */
  protected function buildEntitySummaryContent(array $files): array {
    $summaryData = $files['entity_summary'] ?? [];
    $entitySummary = $summaryData['entity_summary'] ?? [];
    $totals = $summaryData['totals'] ?? [];

    if (empty($entitySummary)) {
      return [
        '#type' => 'container',
        'info' => [
          '#type' => 'html_tag',
          '#tag' => 'p',
          '#attributes' => ['class' => ['audit-info-text']],
          '#value' => '<em>' . $this->t('This section is informational only and does not affect the audit score.') . '</em>',
        ],
        'message' => $this->ui->message(
          (string) $this->t('No content entity types found.'),
          'info'
        ),
      ];
    }

    $content = [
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
        '#value' => $this->buildEntitySummaryText($totals),
      ],
    ];

    $content['overview_table'] = $this->buildEntitySummaryOverviewTable($entitySummary);

    foreach ($entitySummary as $entityTypeId => $data) {
      $detail = $this->buildEntityTypeBundleDetail($entityTypeId, $data);
      if (!empty($detail)) {
        $content['bundle_detail_' . $entityTypeId] = $detail;
      }
    }

    return $content;
  }

  /**
   * Build the summary text for the entity summary section.
   *
   * @param array<string, mixed> $totals
   *   The totals data.
   *
   * @return \Drupal\Core\StringTranslation\TranslatableMarkup
   *   The summary text.
   */
  private function buildEntitySummaryText(array $totals): TranslatableMarkup {
    return $this->t('@types entity types, @bundles bundles, @items total items (@published published, @unpublished unpublished), @revisions total revisions.', [
      '@types' => $totals['entity_types'] ?? 0,
      '@bundles' => $totals['bundles'] ?? 0,
      '@items' => number_format($totals['total_items'] ?? 0),
      '@published' => number_format($totals['published'] ?? 0),
      '@unpublished' => number_format($totals['unpublished'] ?? 0),
      '@revisions' => number_format($totals['revisions'] ?? 0),
    ]);
  }

  /**
   * Build the overview table with one row per entity type.
   *
   * @param array<string, array<string, mixed>> $entitySummary
   *   The entity summary data keyed by entity type ID.
   *
   * @return array<string, mixed>
   *   Render array for the overview table.
   */
  private function buildEntitySummaryOverviewTable(array $entitySummary): array {
    $overviewHeaders = [
      $this->ui->header((string) $this->t('Entity Type')),
      $this->ui->header((string) $this->t('Bundles'), 'center'),
      $this->ui->header((string) $this->t('Published'), 'right'),
      $this->ui->header((string) $this->t('Unpublished'), 'right'),
      $this->ui->header((string) $this->t('Total'), 'right'),
      $this->ui->header((string) $this->t('Revisions'), 'right'),
    ];

    $overviewRows = [];
    foreach ($entitySummary as $entityTypeId => $data) {
      $overviewRows[] = $this->buildEntitySummaryOverviewRow($entityTypeId, $data);
    }

    return $this->ui->table($overviewHeaders, $overviewRows, [
      'empty' => (string) $this->t('No entity types found.'),
    ]);
  }

  /**
   * Build a single row for the entity summary overview table.
   *
   * @param string $entityTypeId
   *   The entity type ID.
   * @param array<string, mixed> $data
   *   The entity type summary data.
   *
   * @return array<string, mixed>
   *   A table row render array.
   */
  private function buildEntitySummaryOverviewRow(string $entityTypeId, array $data): array {
    $entityTotals = $data['totals'] ?? [];
    $bundleCount = count($data['bundles'] ?? []);
    $revisionCell = $data['is_revisionable']
      ? number_format($entityTotals['revisions'] ?? 0)
      : (string) $this->t('N/A');

    return $this->ui->row([
      $this->ui->itemName((string) $data['label'], $entityTypeId),
      $this->ui->cell((string) $bundleCount, ['align' => 'center']),
      $this->ui->cell(number_format($entityTotals['published'] ?? 0), ['align' => 'right']),
      $this->ui->cell(number_format($entityTotals['unpublished'] ?? 0), ['align' => 'right']),
      $this->ui->cell(number_format($entityTotals['total'] ?? 0), ['align' => 'right']),
      $this->ui->cell($revisionCell, ['align' => 'right']),
    ]);
  }

  /**
   * Build the detailed bundle breakdown section for a single entity type.
   *
   * Only builds a section if the entity type has more than one bundle.
   *
   * @param string $entityTypeId
   *   The entity type ID.
   * @param array<string, mixed> $data
   *   The entity type summary data including bundles.
   *
   * @return array<string, mixed>
   *   Render array for the bundle detail section, or empty array if skipped.
   */
  private function buildEntityTypeBundleDetail(string $entityTypeId, array $data): array {
    $bundles = $data['bundles'] ?? [];
    if (count($bundles) <= 1) {
      return [];
    }

    $isRevisionable = !empty($data['is_revisionable']);

    $bundleHeaders = [
      $this->ui->header((string) $this->t('Bundle')),
      $this->ui->header((string) $this->t('Published'), 'right'),
      $this->ui->header((string) $this->t('Unpublished'), 'right'),
      $this->ui->header((string) $this->t('Total'), 'right'),
    ];

    if ($isRevisionable) {
      $bundleHeaders[] = $this->ui->header((string) $this->t('Revisions'), 'right');
    }

    $sortedBundles = $bundles;
    uasort($sortedBundles, function (array $a, array $b): int {
      return ($b['total'] ?? 0) <=> ($a['total'] ?? 0);
    });

    $bundleRows = [];
    foreach ($sortedBundles as $bundleId => $bundleData) {
      $bundleRows[] = $this->buildBundleDetailRow($bundleId, $bundleData, $isRevisionable);
    }

    $sectionTitle = (string) $this->t('@label (@count bundles)', [
      '@label' => $data['label'],
      '@count' => count($bundles),
    ]);

    $bundleTable = $this->ui->table($bundleHeaders, $bundleRows, [
      'empty' => (string) $this->t('No bundles found.'),
    ]);

    return $this->ui->section($sectionTitle, $bundleTable, ['open' => FALSE]);
  }

  /**
   * Build a single row for the bundle detail table.
   *
   * @param string $bundleId
   *   The bundle ID.
   * @param array<string, mixed> $bundleData
   *   The bundle data with counts.
   * @param bool $isRevisionable
   *   Whether the entity type is revisionable.
   *
   * @return array<string, mixed>
   *   A table row render array.
   */
  private function buildBundleDetailRow(string $bundleId, array $bundleData, bool $isRevisionable): array {
    $cells = [
      $this->ui->itemName((string) ($bundleData['label'] ?? $bundleId), $bundleId),
      $this->ui->cell(number_format($bundleData['published'] ?? 0), ['align' => 'right']),
      $this->ui->cell(number_format($bundleData['unpublished'] ?? 0), ['align' => 'right']),
      $this->ui->cell(number_format($bundleData['total'] ?? 0), ['align' => 'right']),
    ];

    if ($isRevisionable) {
      $cells[] = $this->ui->cell(number_format($bundleData['revisions'] ?? 0), ['align' => 'right']);
    }

    return $this->ui->row($cells);
  }

  /**
   * Build the revision table sizes check content.
   *
   * Displays all revision-related database tables with their sizes.
   *
   * @param array<string, mixed> $files
   *   The files data.
   *
   * @return array<string, mixed>
   *   Render array.
   */
  protected function buildRevisionTableSizesContent(array $files): array {
    $revisionTableData = $files['revision_table_sizes'] ?? [];
    $tableSizes = $revisionTableData['table_sizes'] ?? [];
    $tableDetails = $tableSizes['tables'] ?? [];
    $totalMb = (float) ($tableSizes['total_size_mb'] ?? 0);

    if (empty($tableDetails)) {
      return $this->buildEmptyRevisionTablesContent();
    }

    $config = $this->getModuleConfig();
    $thresholdMb = (int) ($config->get('revision_table_size_threshold_mb') ?? 100);
    $exceedsThreshold = $totalMb >= $thresholdMb;

    $summaryText = $this->buildRevisionSizeSummaryText($totalMb, $thresholdMb, $exceedsThreshold);
    $headers = $this->buildRevisionTableHeaders();
    $rows = $this->buildRevisionTableRows($tableDetails, $totalMb, $thresholdMb, $exceedsThreshold);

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
        'empty' => (string) $this->t('No revision tables found.'),
      ]),
    ];
  }

  /**
   * Builds content when no revision tables are found.
   *
   * @return array<string, mixed>
   *   Render array with info message.
   */
  private function buildEmptyRevisionTablesContent(): array {
    return [
      '#type' => 'container',
      'info' => [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#attributes' => ['class' => ['audit-info-text']],
        '#value' => '<em>' . $this->t('This section is informational only and does not affect the audit score.') . '</em>',
      ],
      'message' => $this->ui->message(
        (string) $this->t('No revision tables found in database.'),
        'info'
      ),
    ];
  }

  /**
   * Builds the summary text for revision table sizes.
   *
   * @param float $totalMb
   *   Total size in MB.
   * @param int $thresholdMb
   *   Threshold in MB.
   * @param bool $exceedsThreshold
   *   Whether total exceeds threshold.
   *
   * @return string
   *   The translated summary text.
   */
  private function buildRevisionSizeSummaryText(
    float $totalMb,
    int $thresholdMb,
    bool $exceedsThreshold,
  ): string {
    $statusText = $exceedsThreshold
      ? (string) $this->t('Exceeds threshold')
      : (string) $this->t('Within threshold');

    return (string) $this->t('Total revision table size: @size MB (threshold: @threshold MB). Status: @status.', [
      '@size' => number_format($totalMb, 2),
      '@threshold' => number_format((float) $thresholdMb, 2),
      '@status' => $statusText,
    ]);
  }

  /**
   * Builds table headers for revision sizes table.
   *
   * @return array<int, mixed>
   *   Array of header cells.
   */
  private function buildRevisionTableHeaders(): array {
    return [
      $this->ui->header((string) $this->t('Table')),
      $this->ui->header((string) $this->t('Size (MB)'), 'right'),
    ];
  }

  /**
   * Builds table rows for revision sizes.
   *
   * @param array<string, array<string, mixed>> $tableDetails
   *   Table size data keyed by table name.
   * @param float $totalMb
   *   Total size in MB.
   * @param int $thresholdMb
   *   Threshold in MB.
   * @param bool $exceedsThreshold
   *   Whether total exceeds threshold.
   *
   * @return array<int, mixed>
   *   Array of table rows.
   */
  private function buildRevisionTableRows(
    array $tableDetails,
    float $totalMb,
    int $thresholdMb,
    bool $exceedsThreshold,
  ): array {
    $rows = [];

    // Sort by size descending.
    $sortedTables = $tableDetails;
    uasort($sortedTables, function (array $a, array $b): int {
      return ($b['size_bytes'] ?? 0) <=> ($a['size_bytes'] ?? 0);
    });

    foreach ($sortedTables as $table => $info) {
      $rows[] = $this->ui->row([
        $this->ui->cell((string) $table),
        $this->ui->cell(number_format((float) ($info['size_mb'] ?? 0), 2), ['align' => 'right']),
      ]);
    }

    // Total row.
    $rows[] = $this->ui->row([
      $this->ui->cell('<strong>' . (string) $this->t('Total') . '</strong>'),
      $this->ui->cell('<strong>' . number_format($totalMb, 2) . '</strong>', ['align' => 'right']),
    ]);

    // Threshold row.
    $rows[] = $this->ui->row([
      $this->ui->cell('<strong>' . (string) $this->t('Configured threshold') . '</strong>'),
      $this->ui->cell('<strong>' . number_format((float) $thresholdMb, 2) . '</strong>', ['align' => 'right']),
    ]);

    // Status row.
    $rows[] = $this->buildRevisionStatusRow($exceedsThreshold);

    return $rows;
  }

  /**
   * Builds the status row for the revision sizes table.
   *
   * @param bool $exceedsThreshold
   *   Whether total exceeds threshold.
   *
   * @return array<string, mixed>
   *   The status row render array.
   */
  private function buildRevisionStatusRow(bool $exceedsThreshold): array {
    $statusLabel = $exceedsThreshold
      ? (string) $this->t('Exceeds threshold')
      : (string) $this->t('Within threshold');
    $statusSeverity = $exceedsThreshold ? 'error' : 'success';

    return $this->ui->row([
      $this->ui->cell('<strong>' . (string) $this->t('Status') . '</strong>'),
      $this->ui->cell('<strong>' . $statusLabel . '</strong>', ['align' => 'right']),
    ], $statusSeverity);
  }

}
