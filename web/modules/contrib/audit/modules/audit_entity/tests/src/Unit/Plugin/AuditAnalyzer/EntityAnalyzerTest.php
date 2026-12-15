<?php

declare(strict_types=1);

namespace Drupal\Tests\audit_entity\Unit\Plugin\AuditAnalyzer;

use Drupal\Component\Render\MarkupInterface;
use Drupal\Component\Utility\Html;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\audit\Service\AuditComponentBuilder;
use Drupal\audit_entity\Plugin\AuditAnalyzer\EntityAnalyzer;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\Select;
use Drupal\Core\Database\Schema;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeBundleInfoInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Language\Language;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Entity\ContentEntityNullStorage;
use Drupal\Core\Entity\Sql\SqlContentEntityStorage;
use Drupal\Tests\UnitTestCase;
use Drupal\Tests\audit\Unit\AnalyzerReflectionTrait;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Unit tests for EntityAnalyzer plugin.
 *
 * Tests the analysis of entity content including volume, revisions,
 * translations, and bundle analysis.
 *
 * @coversDefaultClass \Drupal\audit_entity\Plugin\AuditAnalyzer\EntityAnalyzer
 * @group audit
 */
#[Group('audit')]
#[AllowMockObjectsWithoutExpectations]
class EntityAnalyzerTest extends UnitTestCase {

  use AnalyzerReflectionTrait;

  /**
   * The mocked entity type manager.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected $entityTypeManager;

  /**
   * The mocked bundle info service.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\Core\Entity\EntityTypeBundleInfoInterface
   */
  protected $bundleInfo;

  /**
   * The mocked field manager.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\Core\Entity\EntityFieldManagerInterface
   */
  protected $fieldManager;

  /**
   * The mocked database connection.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\Core\Database\Connection
   */
  protected $database;

  /**
   * The mocked language manager.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\Core\Language\LanguageManagerInterface
   */
  protected $languageManager;

  /**
   * The mocked config factory.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\Core\Config\ConfigFactoryInterface
   */
  protected $configFactory;

  /**
   * The mocked component builder.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\audit\Service\AuditComponentBuilder
   */
  protected $componentBuilder;

  /**
   * The analyzer under test.
   *
   * @var \Drupal\audit_entity\Plugin\AuditAnalyzer\EntityAnalyzer
   */
  protected $analyzer;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->entityTypeManager = $this->createMock(EntityTypeManagerInterface::class);
    $this->bundleInfo = $this->createMock(EntityTypeBundleInfoInterface::class);
    $this->fieldManager = $this->createMock(EntityFieldManagerInterface::class);
    $this->database = $this->createMock(Connection::class);
    $this->languageManager = $this->createMock(LanguageManagerInterface::class);
    $this->configFactory = $this->createMock(ConfigFactoryInterface::class);
    $this->componentBuilder = $this->createMock(AuditComponentBuilder::class);

    $plugin_definition = [
      'id' => 'entity',
      'label' => 'Entity Content Analysis',
      'description' => 'Analyzes content volume, revision counts, and translation coverage.',
      'menu_title' => 'Entities',
      'output_directory' => 'entity',
      'weight' => 1,
    ];

    $this->analyzer = new EntityAnalyzer(
      [],
      'entity',
      $plugin_definition,
    );

    // Inject dependencies via reflection.
    $this->setProtectedProperty('entityTypeManager', $this->entityTypeManager);
    $this->setProtectedProperty('bundleInfo', $this->bundleInfo);
    $this->setProtectedProperty('fieldManager', $this->fieldManager);
    $this->setProtectedProperty('database', $this->database);
    $this->setProtectedProperty('languageManager', $this->languageManager);
    $this->setProtectedProperty('configFactory', $this->configFactory);
    $this->setProtectedProperty('ui', $this->componentBuilder);

    // Set up string translation using UnitTestCase helper.
    /** @var \Drupal\Core\StringTranslation\TranslationInterface $translationStub */
    $translationStub = $this->getStringTranslationStub();
    $this->analyzer->setStringTranslation($translationStub);

    // Default language setup (single language).
    $this->languageManager->method('getLanguages')
      ->willReturn(['en' => new Language(['id' => 'en'])]);
    $this->languageManager->method('getDefaultLanguage')
      ->willReturn(new Language(['id' => 'en']));
  }

  /**
   * Creates a mock entity type.
   *
   * @param string $id
   *   The entity type ID.
   * @param string $label
   *   The entity type label.
   * @param string $group
   *   The entity type group.
   * @param bool $revisionable
   *   Whether the entity type is revisionable.
   *
   * @return \Drupal\Core\Entity\EntityTypeInterface
   *   The mock entity type.
   */
  protected function createMockEntityType(string $id, string $label, string $group = 'content', bool $revisionable = TRUE): EntityTypeInterface {
    $entityType = $this->createMock(EntityTypeInterface::class);
    $entityType->method('getLabel')->willReturn($label);
    $entityType->method('getGroup')->willReturn($group);
    $entityType->method('isRevisionable')->willReturn($revisionable);
    $entityType->method('getKey')->willReturnCallback(function ($key) use ($id) {
      return match ($key) {
        'id' => $id . '_id',
        'bundle' => 'type',
        'published' => 'status',
        'langcode' => 'langcode',
        'revision' => 'revision_id',
        default => $key,
      };
    });
    $entityType->method('getBaseTable')->willReturn($id);
    $entityType->method('getRevisionTable')->willReturn($id . '_revision');

    return $entityType;
  }

  /**
   * Sets up the config factory with given settings values.
   *
   * @param array<string, mixed> $values
   *   Configuration key-value pairs.
   */
  protected function setUpEntityConfig(array $values = []): void {
    $config = $this->createMock(ImmutableConfig::class);
    $config->method('get')
      ->willReturnCallback(fn(string $key) => $values[$key] ?? NULL);

    $this->configFactory->method('get')
      ->willReturnCallback(function (string $name) use ($config) {
        if ($name === 'audit_entity.settings') {
          return $config;
        }
        if ($name === 'audit_i18n.settings') {
          $i18nConfig = $this->createMock(ImmutableConfig::class);
          $i18nConfig->method('get')->with('min_translation_percentage')->willReturn(NULL);
          return $i18nConfig;
        }
        return NULL;
      });
  }

  /**
   * Tests getAuditChecks returns expected structure.
   *
   * @covers ::getAuditChecks
   */
  public function testGetAuditChecksReturnsExpectedStructure(): void {
    $checks = $this->analyzer->getAuditChecks();

    $expected_keys = [
      'content_inventory',
      'revision_analysis',
      'translation_coverage',
      'entity_summary',
      'revision_table_sizes',
    ];

    foreach ($expected_keys as $key) {
      $this->assertArrayHasKey($key, $checks, "Missing check: $key");
      $this->assertArrayHasKey('label', $checks[$key]);
      $this->assertArrayHasKey('description', $checks[$key]);
      $this->assertArrayHasKey('file_key', $checks[$key]);
      $this->assertArrayHasKey('affects_score', $checks[$key]);
    }

    // Scoring checks should affect score.
    $this->assertTrue($checks['content_inventory']['affects_score']);
    $this->assertTrue($checks['revision_analysis']['affects_score']);
    $this->assertTrue($checks['translation_coverage']['affects_score']);

    // Informational sections do not affect score.
    $this->assertFalse($checks['entity_summary']['affects_score']);
    $this->assertFalse($checks['revision_table_sizes']['affects_score']);
  }

  /**
   * Tests getAuditChecks score weights match SCORE_WEIGHTS.
   *
   * @covers ::getAuditChecks
   */
  public function testGetAuditChecksWeightsMatchConstants(): void {
    $checks = $this->analyzer->getAuditChecks();

    // empty_bundles + unpublished_bundles.
    $this->assertEquals(45, $checks['content_inventory']['weight']);
    // revision_bloat + revision_table_size.
    $this->assertEquals(40, $checks['revision_analysis']['weight']);
    $this->assertEquals(15, $checks['translation_coverage']['weight']);
  }

  /**
   * Tests buildConfigurationForm returns expected form elements.
   *
   * @covers ::buildConfigurationForm
   */
  public function testBuildConfigurationForm(): void {
    $form = $this->analyzer->buildConfigurationForm([]);

    $this->assertArrayHasKey('empty_bundle_threshold', $form);
    $this->assertEquals('number', $form['empty_bundle_threshold']['#type']);
    $this->assertEquals(1, $form['empty_bundle_threshold']['#default_value']);

    $this->assertArrayHasKey('revision_threshold_node', $form);
    $this->assertEquals('number', $form['revision_threshold_node']['#type']);
    $this->assertEquals(100, $form['revision_threshold_node']['#default_value']);

    $this->assertArrayHasKey('revision_threshold_paragraph', $form);
    $this->assertEquals(50, $form['revision_threshold_paragraph']['#default_value']);

    $this->assertArrayHasKey('revision_table_size_threshold_mb', $form);
    $this->assertEquals(100, $form['revision_table_size_threshold_mb']['#default_value']);
  }

  /**
   * Tests buildConfigurationForm uses provided config values.
   *
   * @covers ::buildConfigurationForm
   */
  public function testBuildConfigurationFormUsesProvidedConfig(): void {
    $config = [
      'empty_bundle_threshold' => 5,
      'revision_threshold_node' => 200,
      'revision_threshold_paragraph' => 100,
      'revision_table_size_threshold_mb' => 500,
    ];

    $form = $this->analyzer->buildConfigurationForm($config);

    $this->assertEquals(5, $form['empty_bundle_threshold']['#default_value']);
    $this->assertEquals(200, $form['revision_threshold_node']['#default_value']);
    $this->assertEquals(100, $form['revision_threshold_paragraph']['#default_value']);
    $this->assertEquals(500, $form['revision_table_size_threshold_mb']['#default_value']);
  }

  /**
   * Tests getContentEntityTypes filters by group and excludes internal.
   *
   * @covers ::getContentEntityTypes
   */
  public function testGetContentEntityTypesFiltersCorrectly(): void {
    $nodeType = $this->createMockEntityType('node', 'Content', 'content');
    $userType = $this->createMockEntityType('user', 'User', 'content');
    $fileType = $this->createMockEntityType('file', 'File', 'files');
    // Should be excluded.
    $shortcutType = $this->createMockEntityType('shortcut', 'Shortcut', 'content');

    $this->entityTypeManager->method('getDefinitions')
      ->willReturn([
        'node' => $nodeType,
        'user' => $userType,
        'file' => $fileType,
        'shortcut' => $shortcutType,
      ]);

    $result = $this->invokeProtectedMethod('getContentEntityTypes');

    // Should include content group types.
    $this->assertArrayHasKey('node', $result);
    $this->assertArrayHasKey('user', $result);

    // Should exclude non-content groups.
    $this->assertArrayNotHasKey('file', $result);

    // Should exclude EXCLUDED_ENTITY_TYPES.
    $this->assertArrayNotHasKey('shortcut', $result);
  }

  /**
   * Tests calculateEmptyBundleScore with all bundles having content.
   *
   * @covers ::calculateEmptyBundleScore
   */
  public function testCalculateEmptyBundleScoreAllBundlesHaveContent(): void {
    $this->setUpEntityConfig(['empty_bundle_threshold' => 1]);

    $results = [
      'node' => [
        'article' => ['counts' => ['total' => 10]],
        'page' => ['counts' => ['total' => 5]],
      ],
    ];

    $result = $this->invokeProtectedMethod('calculateEmptyBundleScore', [$results]);

    $this->assertEquals(100, $result['score']);
    $this->assertEquals(25, $result['weight']);
    $this->assertArrayHasKey('label', $result);
    $this->assertArrayHasKey('description', $result);
  }

  /**
   * Tests calculateEmptyBundleScore with empty bundles.
   *
   * @covers ::calculateEmptyBundleScore
   */
  public function testCalculateEmptyBundleScoreWithEmptyBundles(): void {
    $this->setUpEntityConfig(['empty_bundle_threshold' => 1]);

    $results = [
      'node' => [
        'article' => ['counts' => ['total' => 10]],
        'page' => ['counts' => ['total' => 0]],
        'blog' => ['counts' => ['total' => 0]],
      ],
    ];

    $result = $this->invokeProtectedMethod('calculateEmptyBundleScore', [$results]);

    // 2 of 3 bundles empty = 67% penalty.
    $this->assertLessThan(100, $result['score']);
    $this->assertGreaterThan(0, $result['score']);
  }

  /**
   * Tests calculateUnpublishedBundleScore with published content.
   *
   * @covers ::calculateUnpublishedBundleScore
   */
  public function testCalculateUnpublishedBundleScoreAllPublished(): void {
    $results = [
      'node' => [
        'article' => ['counts' => ['total' => 10, 'published' => 10, 'unpublished' => 0]],
        'page' => ['counts' => ['total' => 5, 'published' => 5, 'unpublished' => 0]],
      ],
    ];

    $result = $this->invokeProtectedMethod('calculateUnpublishedBundleScore', [$results]);

    $this->assertEquals(100, $result['score']);
    $this->assertEquals(20, $result['weight']);
  }

  /**
   * Tests calculateUnpublishedBundleScore with unpublished-only bundles.
   *
   * @covers ::calculateUnpublishedBundleScore
   */
  public function testCalculateUnpublishedBundleScoreWithUnpublishedBundles(): void {
    $results = [
      'node' => [
        'article' => ['counts' => ['total' => 10, 'published' => 10, 'unpublished' => 0]],
        'page' => ['counts' => ['total' => 5, 'published' => 0, 'unpublished' => 5]],
      ],
    ];

    $result = $this->invokeProtectedMethod('calculateUnpublishedBundleScore', [$results]);

    // 1 of 2 bundles unpublished-only = 50% * 50 penalty = 25 points deduction.
    $this->assertEquals(75, $result['score']);
  }

  /**
   * Tests calculateRevisionBloatScore with no bloated entities.
   *
   * @covers ::calculateRevisionBloatScore
   */
  public function testCalculateRevisionBloatScoreNoBloat(): void {
    // Set empty revision data (no bloated entities).
    $this->setProtectedProperty('revisionData', []);

    $result = $this->invokeProtectedMethod('calculateRevisionBloatScore');

    $this->assertEquals(100, $result['score']);
    $this->assertEquals(25, $result['weight']);
  }

  /**
   * Tests calculateRevisionBloatScore with bloated entities.
   *
   * @covers ::calculateRevisionBloatScore
   */
  public function testCalculateRevisionBloatScoreWithBloat(): void {
    // Set revision data with bloated entities.
    $this->setProtectedProperty('revisionData', [
      'node' => [
        ['entity_id' => 1, 'revision_count' => 150],
        ['entity_id' => 2, 'revision_count' => 200],
      ],
    ]);

    $result = $this->invokeProtectedMethod('calculateRevisionBloatScore');

    // 2 bloated entities * 5 = 10 points deduction.
    $this->assertEquals(90, $result['score']);
  }

  /**
   * Tests calculateTranslationCoverageScore for single language site.
   *
   * @covers ::calculateTranslationCoverageScore
   */
  public function testCalculateTranslationCoverageScoreSingleLanguage(): void {
    $results = [
      'node' => [
        'article' => ['language_counts' => []],
      ],
    ];

    $result = $this->invokeProtectedMethod('calculateTranslationCoverageScore', [$results]);

    $this->assertEquals(100, $result['score']);
    $this->assertStringContainsString('not multilingual', $result['description']);
  }

  /**
   * Tests buildCheckContent returns empty for unknown check_id.
   *
   * @covers ::buildCheckContent
   */
  public function testBuildCheckContentReturnsEmptyForUnknownCheck(): void {
    $result = $this->analyzer->buildCheckContent('nonexistent', []);
    $this->assertEmpty($result);
  }

  /**
   * Tests buildCheckContent for content_inventory with no issues.
   *
   * @covers ::buildCheckContent
   * @covers ::buildContentInventoryContent
   */
  public function testBuildCheckContentContentInventoryNoIssues(): void {
    $this->componentBuilder->method('buildIssueListFromResults')
      ->willReturn(['#type' => 'issue_list']);

    $data = [
      '_files' => [
        'content_inventory' => [
          'results' => [],
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent('content_inventory', $data);
    $this->assertArrayHasKey('#type', $result);
  }

  /**
   * Tests buildCheckContent for entity_summary with data.
   *
   * @covers ::buildCheckContent
   * @covers ::buildEntitySummaryContent
   */
  public function testBuildCheckContentEntitySummaryWithData(): void {
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);
    $this->componentBuilder->method('header')
      ->willReturn(['#type' => 'header']);
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'row']);
    $this->componentBuilder->method('itemName')
      ->willReturn('<span>Item Name</span>');
    $this->componentBuilder->method('cell')
      ->willReturn(['#type' => 'cell']);
    $this->componentBuilder->method('section')
      ->willReturn(['#type' => 'section']);

    $data = [
      '_files' => [
        'entity_summary' => [
          'entity_summary' => [
            'node' => [
              'label' => 'Content',
              'bundles' => [
                'article' => ['total' => 10, 'published' => 8, 'unpublished' => 2],
                'page' => ['total' => 5, 'published' => 5, 'unpublished' => 0],
              ],
              'totals' => ['total' => 15, 'published' => 13, 'unpublished' => 2],
              'is_revisionable' => TRUE,
            ],
          ],
          'totals' => [
            'entity_types' => 1,
            'bundles' => 2,
            'total_items' => 15,
            'published' => 13,
            'unpublished' => 2,
            'revisions' => 30,
          ],
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent('entity_summary', $data);
    $this->assertArrayHasKey('#type', $result);
    $this->assertArrayHasKey('overview_table', $result);
  }

  /**
   * Tests buildCheckContent for revision_table_sizes with no data.
   *
   * @covers ::buildCheckContent
   * @covers ::buildRevisionTableSizesContent
   */
  public function testBuildCheckContentRevisionTableSizesEmpty(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'message']);

    $this->setUpEntityConfig(['revision_table_size_threshold_mb' => 100]);

    $data = [
      '_files' => [
        'revision_table_sizes' => [
          'table_sizes' => [
            'tables' => [],
            'total_size_mb' => 0,
          ],
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent('revision_table_sizes', $data);
    $this->assertArrayHasKey('#type', $result);
  }

  /**
   * Tests buildCheckContent for translation_coverage on single language site.
   *
   * @covers ::buildCheckContent
   * @covers ::buildTranslationCoverageContent
   */
  public function testBuildCheckContentTranslationCoverageSingleLanguage(): void {
    $data = [
      '_files' => [
        'translation_coverage' => [
          'results' => [],
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent('translation_coverage', $data);
    $this->assertArrayHasKey('#type', $result);
  }

  /**
   * Tests getModuleConfig returns config object.
   *
   * @covers ::getModuleConfig
   */
  public function testGetModuleConfig(): void {
    $this->setUpEntityConfig(['empty_bundle_threshold' => 5]);

    $result = $this->invokeProtectedMethod('getModuleConfig');

    $this->assertInstanceOf(ImmutableConfig::class, $result);
  }

  /**
   * Tests getMinTranslationPercentage returns default value.
   *
   * @covers ::getMinTranslationPercentage
   */
  public function testGetMinTranslationPercentageDefault(): void {
    $i18nConfig = $this->createMock(ImmutableConfig::class);
    $i18nConfig->method('get')
      ->with('min_translation_percentage')
      ->willReturn(NULL);
    $this->configFactory->method('get')
      ->with('audit_i18n.settings')
      ->willReturn($i18nConfig);

    $result = $this->invokeProtectedMethod('getMinTranslationPercentage');

    $this->assertEquals(80, $result);
  }

  /**
   * Tests getMinTranslationPercentage returns audit_i18n value.
   *
   * @covers ::getMinTranslationPercentage
   */
  public function testGetMinTranslationPercentageFromI18n(): void {
    $this->configFactory->method('get')
      ->willReturnCallback(function (string $name) {
        if ($name === 'audit_i18n.settings') {
          $i18nConfig = $this->createMock(ImmutableConfig::class);
          $i18nConfig->method('get')->with('min_translation_percentage')->willReturn(90);
          return $i18nConfig;
        }
        return $this->createMock(ImmutableConfig::class);
      });

    $result = $this->invokeProtectedMethod('getMinTranslationPercentage');

    $this->assertEquals(90, $result);
  }

  /**
   * Tests getBundleLanguageCounts with single language.
   *
   * @covers ::getBundleLanguageCounts
   */
  public function testGetBundleLanguageCountsSingleLanguage(): void {
    $entityType = $this->createMockEntityType('node', 'Content');

    $result = $this->invokeProtectedMethod('getBundleLanguageCounts', ['node', $entityType, ['article']]);

    $this->assertIsArray($result);
    $this->assertEmpty($result);
  }

  /**
   * Tests collectRevisionData with no revisionable types.
   *
   * @covers ::collectRevisionData
   */
  public function testCollectRevisionDataNoRevisionable(): void {
    $results = ['node' => ['article' => []]];

    $entityType = $this->createMock(EntityTypeInterface::class);
    $entityType->method('isRevisionable')->willReturn(FALSE);
    $this->entityTypeManager->method('getDefinition')
      ->with('node')
      ->willReturn($entityType);

    $this->invokeProtectedMethod('collectRevisionData', [$results]);

    $reflection = new \ReflectionClass($this->analyzer);
    $property = $reflection->getProperty('revisionData');
    $revisionData = $property->getValue($this->analyzer);

    $this->assertIsArray($revisionData);
    $this->assertEmpty($revisionData);
  }

  /**
   * Tests getTopRevisions when entity type is not revisionable.
   *
   * @covers ::getTopRevisions
   */
  public function testGetTopRevisionsNotRevisionable(): void {
    $entityType = $this->createMock(EntityTypeInterface::class);
    $entityType->method('isRevisionable')->willReturn(FALSE);

    $this->entityTypeManager->method('getDefinition')
      ->with('custom_entity')
      ->willReturn($entityType);

    $result = $this->invokeProtectedMethod('getTopRevisions', ['custom_entity']);

    $this->assertIsArray($result);
    $this->assertEmpty($result);
  }

  /**
   * Tests getRevisionTableSizes returns cached data.
   *
   * @covers ::getRevisionTableSizes
   */
  public function testGetRevisionTableSizesCached(): void {
    $cachedData = [
      'total_size_bytes' => 104857600,
      'total_size_mb' => 100.0,
      'tables' => ['node_revision' => ['size_mb' => 50.0, 'size_bytes' => 52428800]],
    ];
    $this->setProtectedProperty('revisionTableData', $cachedData);

    $result = $this->invokeProtectedMethod('getRevisionTableSizes');

    $this->assertIsArray($result);
    $this->assertEquals(100.0, $result['total_size_mb']);
    $this->assertEquals(104857600, $result['total_size_bytes']);
  }

  /**
   * Tests getEntityCustomFilters returns filter config.
   *
   * @covers ::getEntityCustomFilters
   */
  public function testGetEntityCustomFilters(): void {
    $result = $this->invokeProtectedMethod('getEntityCustomFilters');

    $this->assertIsArray($result);
    $this->assertArrayHasKey('entity-type', $result);
    $this->assertArrayHasKey('bundle', $result);
    $this->assertEquals('Entity Type', $result['entity-type']['label']);
    $this->assertEquals('Bundle', $result['bundle']['label']);
  }

  /**
   * Tests buildContentInventoryFile returns file structure.
   *
   * @covers ::buildContentInventoryFile
   */
  public function testBuildContentInventoryFile(): void {
    $this->setUpEntityConfig(['empty_bundle_threshold' => 1]);

    $results = [
      'node' => [
        'article' => [
          'label' => 'Article',
          'counts' => ['total' => 10, 'published' => 8, 'unpublished' => 2],
          'language_counts' => [],
        ],
        'page' => [
          'label' => 'Page',
          'counts' => ['total' => 0, 'published' => 0, 'unpublished' => 0],
          'language_counts' => [],
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod('buildContentInventoryFile', [$results]);

    $this->assertIsArray($result);
    $this->assertArrayHasKey('summary', $result);
    $this->assertArrayHasKey('results', $result);
    $this->assertArrayHasKey('entity_data', $result);
  }

  /**
   * Tests buildEntitySummaryFile returns summary structure.
   *
   * @covers ::buildEntitySummaryFile
   */
  public function testBuildEntitySummaryFile(): void {
    $nodeType = $this->createMockEntityType('node', 'Content');
    $this->entityTypeManager->method('getDefinitions')
      ->willReturn(['node' => $nodeType]);

    $results = [
      'node' => [
        'article' => [
          'label' => 'Article',
          'counts' => ['total' => 10, 'published' => 8, 'unpublished' => 2],
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod('buildEntitySummaryFile', [$results]);

    $this->assertIsArray($result);
    $this->assertArrayHasKey('summary', $result);
    $this->assertArrayHasKey('entity_summary', $result);
    $this->assertArrayHasKey('totals', $result);
  }

  /**
   * Tests buildRevisionAnalysisFile returns file structure.
   *
   * @covers ::buildRevisionAnalysisFile
   */
  public function testBuildRevisionAnalysisFile(): void {
    $this->setProtectedProperty('revisionData', [
      'node' => [
        [
          'entity_id' => 1,
          'entity_type' => 'node',
          'label' => 'Test Node',
          'bundle' => 'article',
          'revision_count' => 150,
          'severity' => 'error',
        ],
      ],
    ]);

    $result = $this->invokeProtectedMethod('buildRevisionAnalysisFile');

    $this->assertIsArray($result);
    $this->assertArrayHasKey('summary', $result);
    $this->assertArrayHasKey('revision_data', $result);
    $this->assertArrayHasKey('table_sizes', $result);
  }

  /**
   * Tests buildRevisionTableSizesFile returns file structure.
   *
   * @covers ::buildRevisionTableSizesFile
   */
  public function testBuildRevisionTableSizesFile(): void {
    $cachedData = [
      'total_size_bytes' => 104857600,
      'total_size_mb' => 100.0,
      'tables' => ['node_revision' => ['size_mb' => 50.0, 'size_bytes' => 52428800]],
    ];
    $this->setProtectedProperty('revisionTableData', $cachedData);

    $result = $this->invokeProtectedMethod('buildRevisionTableSizesFile');

    $this->assertIsArray($result);
    $this->assertArrayHasKey('summary', $result);
    $this->assertArrayHasKey('table_sizes', $result);
    $this->assertEquals(100.0, $result['table_sizes']['total_size_mb']);
  }

  /**
   * Tests buildTranslationCoverageFile for single language site.
   *
   * @covers ::buildTranslationCoverageFile
   */
  public function testBuildTranslationCoverageFileSingleLanguage(): void {
    $results = [
      'node' => [
        'article' => ['language_counts' => []],
      ],
    ];

    $result = $this->invokeProtectedMethod('buildTranslationCoverageFile', [$results]);

    $this->assertIsArray($result);
    $this->assertArrayHasKey('summary', $result);
    $this->assertArrayHasKey('results', $result);
  }

  /**
   * Tests buildRevisionAnalysisContent returns render array.
   *
   * @covers ::buildRevisionAnalysisContent
   */
  public function testBuildRevisionAnalysisContent(): void {
    $this->componentBuilder->method('buildIssueListFromResults')
      ->willReturn(['#type' => 'issue_list']);

    $files = [
      'revision_analysis' => [
        'results' => [
          [
            'severity' => 'error',
            'code' => 'REVISION_EXCESSIVE',
            'message' => 'Test message',
            'details' => [
              'entity_type' => 'node',
              'entity_id' => 1,
              'label' => 'Test',
              'bundle' => 'article',
              'revision_count' => 150,
            ],
          ],
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod('buildRevisionAnalysisContent', [$files]);

    $this->assertIsArray($result);
    $this->assertArrayHasKey('#type', $result);
  }

  /**
   * Tests that site-derived labels are escaped in issue descriptions.
   *
   * @covers ::buildContentInventoryDescription
   * @covers ::buildTranslationIssueDescription
   */
  public function testIssueDescriptionsEscapeSiteLabels(): void {
    $payload = '<img src="https://attacker.example/x.png">';

    $inventory = $this->invokeProtectedMethod('buildContentInventoryDescription', [
      'node',
      $payload,
      'article',
      'BUNDLE_EMPTY',
    ]);
    $this->assertStringContainsString('&lt;img', $inventory);
    $this->assertStringNotContainsString('<img', $inventory);

    $translation = $this->invokeProtectedMethod('buildTranslationIssueDescription', ['node', $payload, 'en', 50.0]);
    $this->assertStringContainsString('&lt;img', $translation);
    $this->assertStringNotContainsString('<img', $translation);
  }

  /**
   * Tests collectRevisionCountsByBundle with no revisionable types.
   *
   * @covers ::collectRevisionCountsByBundle
   */
  public function testCollectRevisionCountsByBundle(): void {
    $entityType = $this->createMock(EntityTypeInterface::class);
    $entityType->method('isRevisionable')->willReturn(FALSE);

    $contentEntityTypes = ['custom_entity' => $entityType];

    $this->invokeProtectedMethod('collectRevisionCountsByBundle', [$contentEntityTypes]);

    $reflection = new \ReflectionClass($this->analyzer);
    $property = $reflection->getProperty('revisionCountsByBundle');
    $revisionCounts = $property->getValue($this->analyzer);

    $this->assertIsArray($revisionCounts);
    $this->assertEmpty($revisionCounts);
  }

  /**
   * Tests getRevisionThreshold returns configured node threshold.
   *
   * @covers ::getRevisionThreshold
   */
  public function testGetRevisionThresholdNode(): void {
    $this->setUpEntityConfig([
      'revision_threshold_node' => 200,
      'revision_threshold_paragraph' => 75,
    ]);

    $result = $this->invokeProtectedMethod('getRevisionThreshold', ['node']);

    $this->assertEquals(200, $result);
  }

  /**
   * Tests getRevisionThreshold returns configured paragraph threshold.
   *
   * @covers ::getRevisionThreshold
   */
  public function testGetRevisionThresholdParagraph(): void {
    $this->setUpEntityConfig([
      'revision_threshold_paragraph' => 75,
    ]);

    $result = $this->invokeProtectedMethod('getRevisionThreshold', ['paragraph']);

    $this->assertEquals(75, $result);
  }

  /**
   * Tests getRevisionThreshold returns default for unknown entity type.
   *
   * @covers ::getRevisionThreshold
   */
  public function testGetRevisionThresholdDefault(): void {
    $this->setUpEntityConfig([]);

    $result = $this->invokeProtectedMethod('getRevisionThreshold', ['media']);

    $this->assertEquals(50, $result);
  }

  /**
   * Tests getRevisionTableInfo returns NULL for non-revisionable type.
   *
   * @covers ::getRevisionTableInfo
   */
  public function testGetRevisionTableInfoNotRevisionable(): void {
    $entityType = $this->createMock(EntityTypeInterface::class);
    $entityType->method('isRevisionable')->willReturn(FALSE);

    $this->entityTypeManager->method('getDefinition')
      ->with('custom_entity')
      ->willReturn($entityType);

    $result = $this->invokeProtectedMethod('getRevisionTableInfo', ['custom_entity']);

    $this->assertNull($result);
  }

  /**
   * Tests getRevisionTableInfo returns NULL when table doesn't exist.
   *
   * @covers ::getRevisionTableInfo
   */
  public function testGetRevisionTableInfoTableMissing(): void {
    $entityType = $this->createMockEntityType('node', 'Content', 'content', TRUE);

    $this->entityTypeManager->method('getDefinition')
      ->with('node')
      ->willReturn($entityType);

    $schema = $this->createMock(Schema::class);
    $schema->method('tableExists')->willReturn(FALSE);
    $this->database->method('schema')->willReturn($schema);

    $result = $this->invokeProtectedMethod('getRevisionTableInfo', ['node']);

    $this->assertNull($result);
  }

  /**
   * Tests getRevisionTableInfo returns info when table exists.
   *
   * @covers ::getRevisionTableInfo
   */
  public function testGetRevisionTableInfoReturnsInfo(): void {
    $entityType = $this->createMockEntityType('node', 'Content', 'content', TRUE);

    $this->entityTypeManager->method('getDefinition')
      ->with('node')
      ->willReturn($entityType);

    $schema = $this->createMock(Schema::class);
    $schema->method('tableExists')->willReturn(TRUE);
    $this->database->method('schema')->willReturn($schema);

    $result = $this->invokeProtectedMethod('getRevisionTableInfo', ['node']);

    $this->assertIsArray($result);
    $this->assertArrayHasKey('revision_table', $result);
    $this->assertArrayHasKey('id_key', $result);
    $this->assertArrayHasKey('revision_id_key', $result);
    $this->assertEquals('node_revision', $result['revision_table']);
  }

  /**
   * Tests getRevisionTableInfo returns NULL on exception.
   *
   * @covers ::getRevisionTableInfo
   */
  public function testGetRevisionTableInfoException(): void {
    $this->entityTypeManager->method('getDefinition')
      ->willThrowException(new \Exception('Not found'));

    $result = $this->invokeProtectedMethod('getRevisionTableInfo', ['nonexistent']);

    $this->assertNull($result);
  }

  /**
   * Tests buildRevisionEntry builds correct structure.
   *
   * @covers ::buildRevisionEntry
   */
  public function testBuildRevisionEntry(): void {
    $row = (object) [
      'nid' => 42,
      'revision_count' => 150,
    ];

    $storage = $this->createMock(EntityStorageInterface::class);
    $storage->method('load')->willReturn(NULL);
    $this->entityTypeManager->method('getStorage')
      ->with('node')
      ->willReturn($storage);

    $result = $this->invokeProtectedMethod('buildRevisionEntry', [
      $row, 'nid', 'node', 100,
    ]);

    $this->assertIsArray($result);
    $this->assertEquals(42, $result['entity_id']);
    $this->assertEquals('node', $result['entity_type']);
    $this->assertEquals(150, $result['revision_count']);
    $this->assertEquals('unknown', $result['bundle']);
    $this->assertContains($result['severity'], ['error', 'warning']);
  }

  /**
   * Tests that buildRevisionEntry only shows labels the viewer may see.
   *
   * @param bool $access
   *   Whether the viewer has "view label" access to the entity.
   * @param string $expected
   *   The expected label.
   *
   * @covers ::buildRevisionEntry
   * @dataProvider revisionEntryLabelAccessProvider
   */
  #[DataProvider('revisionEntryLabelAccessProvider')]
  public function testBuildRevisionEntryLabelAccess(bool $access, string $expected): void {
    $entity = $this->createMock(EntityInterface::class);
    $entity->method('access')->with('view label')->willReturn($access);
    $entity->method('label')->willReturn('Unpublished draft');
    $entity->method('bundle')->willReturn('article');

    $storage = $this->createMock(EntityStorageInterface::class);
    $storage->method('load')->willReturn($entity);
    $this->entityTypeManager->method('getStorage')->willReturn($storage);

    $result = $this->invokeProtectedMethod('buildRevisionEntry', [
      (object) ['nid' => 42, 'revision_count' => 150], 'nid', 'node', 100,
    ]);

    $this->assertSame($expected, $result['label']);
    $this->assertSame('article', $result['bundle']);
  }

  /**
   * Data provider for testBuildRevisionEntryLabelAccess().
   *
   * @return array<string, array{bool, string}>
   *   The access result and the expected label.
   */
  public static function revisionEntryLabelAccessProvider(): array {
    return [
      'label visible' => [TRUE, 'Unpublished draft'],
      'label hidden' => [FALSE, 'Entity #42'],
    ];
  }

  /**
   * Tests buildRevisionEntry severity is error when count > threshold*2.
   *
   * @covers ::buildRevisionEntry
   */
  public function testBuildRevisionEntrySeverityError(): void {
    $row = (object) [
      'nid' => 1,
      'revision_count' => 250,
    ];

    $storage = $this->createMock(EntityStorageInterface::class);
    $storage->method('load')->willReturn(NULL);
    $this->entityTypeManager->method('getStorage')
      ->willReturn($storage);

    $result = $this->invokeProtectedMethod('buildRevisionEntry', [
      $row, 'nid', 'node', 100,
    ]);

    $this->assertEquals('error', $result['severity']);
  }

  /**
   * Tests buildRevisionEntry severity is warning when count <= threshold*2.
   *
   * @covers ::buildRevisionEntry
   */
  public function testBuildRevisionEntrySeverityWarning(): void {
    $row = (object) [
      'nid' => 1,
      'revision_count' => 150,
    ];

    $storage = $this->createMock(EntityStorageInterface::class);
    $storage->method('load')->willReturn(NULL);
    $this->entityTypeManager->method('getStorage')
      ->willReturn($storage);

    $result = $this->invokeProtectedMethod('buildRevisionEntry', [
      $row, 'nid', 'node', 100,
    ]);

    $this->assertEquals('warning', $result['severity']);
  }

  /**
   * Tests queryTopRevisions returns empty on exception.
   *
   * @covers ::queryTopRevisions
   */
  public function testQueryTopRevisionsException(): void {
    $this->database->method('select')
      ->willThrowException(new \Exception('DB error'));

    $tableInfo = [
      'revision_table' => 'node_revision',
      'id_key' => 'nid',
      'revision_id_key' => 'revision_id',
    ];

    $result = $this->invokeProtectedMethod('queryTopRevisions', [
      $tableInfo, 'node', 100,
    ]);

    $this->assertIsArray($result);
    $this->assertEmpty($result);
  }

  /**
   * Tests queryTopRevisions returns results from database.
   *
   * @covers ::queryTopRevisions
   */
  public function testQueryTopRevisionsWithResults(): void {
    $mockSelect = $this->createMock(Select::class);
    $mockSelect->method('fields')->willReturnSelf();
    $mockSelect->method('groupBy')->willReturnSelf();
    $mockSelect->method('orderBy')->willReturnSelf();
    $mockSelect->method('range')->willReturnSelf();
    $mockSelect->method('addExpression')->willReturnSelf();
    $mockSelect->method('having')->willReturnSelf();

    $rows = [
      (object) ['nid' => 1, 'revision_count' => 150],
      (object) ['nid' => 2, 'revision_count' => 200],
    ];
    $mockSelect->method('execute')->willReturn(new \ArrayIterator($rows));

    $this->database->method('select')->willReturn($mockSelect);

    $storage = $this->createMock(EntityStorageInterface::class);
    $storage->method('load')->willReturn(NULL);
    $this->entityTypeManager->method('getStorage')
      ->willReturn($storage);

    $tableInfo = [
      'revision_table' => 'node_revision',
      'id_key' => 'nid',
      'revision_id_key' => 'revision_id',
    ];

    $result = $this->invokeProtectedMethod('queryTopRevisions', [
      $tableInfo, 'node', 100,
    ]);

    $this->assertIsArray($result);
    $this->assertCount(2, $result);
    $this->assertEquals(1, $result[0]['entity_id']);
    $this->assertEquals(150, $result[0]['revision_count']);
  }

  /**
   * Tests queryRevisionTableSizes returns empty for non-MySQL.
   *
   * @covers ::queryRevisionTableSizes
   */
  public function testQueryRevisionTableSizesNonMysql(): void {
    $this->database->method('driver')->willReturn('pgsql');

    $result = $this->invokeProtectedMethod('queryRevisionTableSizes');

    $this->assertIsArray($result);
    $this->assertCount(2, $result);
    $this->assertEmpty($result[0]);
    $this->assertEquals(0, $result[1]);
  }

  /**
   * Tests queryRevisionTableSizes returns data for MySQL.
   *
   * @covers ::queryRevisionTableSizes
   */
  public function testQueryRevisionTableSizesMysql(): void {
    $this->database->method('driver')->willReturn('mysql');

    $rows = [
      (object) [
        'table_name' => 'node_revision',
        'size_bytes' => 52428800,
      ],
      (object) [
        'table_name' => 'node_field_revision',
        'size_bytes' => 26214400,
      ],
    ];
    $mockResult = new \ArrayIterator($rows);
    $this->database->method('query')->willReturn($mockResult);

    $result = $this->invokeProtectedMethod('queryRevisionTableSizes');

    $this->assertIsArray($result);
    [$tableDetails, $totalSize] = $result;
    $this->assertArrayHasKey('node_revision', $tableDetails);
    $this->assertArrayHasKey('node_field_revision', $tableDetails);
    $this->assertEquals(78643200, $totalSize);
    $this->assertEquals(50.0, $tableDetails['node_revision']['size_mb']);
  }

  /**
   * Tests countUnpublishedOnlyBundles with mixed bundles.
   *
   * @covers ::countUnpublishedOnlyBundles
   */
  public function testCountUnpublishedOnlyBundles(): void {
    $results = [
      'node' => [
        'article' => [
          'counts' => [
            'total' => 10,
            'published' => 10,
            'unpublished' => 0,
          ],
        ],
        'page' => [
          'counts' => [
            'total' => 5,
            'published' => 0,
            'unpublished' => 5,
          ],
        ],
        'blog' => [
          'counts' => [
            'total' => 0,
            'published' => 0,
            'unpublished' => 0,
          ],
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod('countUnpublishedOnlyBundles', [$results]);

    $this->assertIsArray($result);
    $this->assertEquals(3, $result[0]);
    $this->assertEquals(1, $result[1]);
  }

  /**
   * Tests isBundleUnpublishedOnly with unpublished-only bundle.
   *
   * @covers ::isBundleUnpublishedOnly
   */
  public function testIsBundleUnpublishedOnlyTrue(): void {
    $counts = ['total' => 5, 'published' => 0, 'unpublished' => 5];

    $result = $this->invokeProtectedMethod('isBundleUnpublishedOnly', [$counts]);

    $this->assertTrue($result);
  }

  /**
   * Tests isBundleUnpublishedOnly with published content.
   *
   * @covers ::isBundleUnpublishedOnly
   */
  public function testIsBundleUnpublishedOnlyFalseWithPublished(): void {
    $counts = ['total' => 10, 'published' => 8, 'unpublished' => 2];

    $result = $this->invokeProtectedMethod('isBundleUnpublishedOnly', [$counts]);

    $this->assertFalse($result);
  }

  /**
   * Tests isBundleUnpublishedOnly with empty bundle.
   *
   * @covers ::isBundleUnpublishedOnly
   */
  public function testIsBundleUnpublishedOnlyFalseEmpty(): void {
    $counts = ['total' => 0, 'published' => 0, 'unpublished' => 0];

    $result = $this->invokeProtectedMethod('isBundleUnpublishedOnly', [$counts]);

    $this->assertFalse($result);
  }

  /**
   * Tests countIncompleteBundles with no multilingual data.
   *
   * @covers ::countIncompleteBundles
   */
  public function testCountIncompleteBundlesNoMultilingual(): void {
    $results = [
      'node' => [
        'article' => ['language_counts' => []],
      ],
    ];

    $result = $this->invokeProtectedMethod('countIncompleteBundles', [
      $results, 'en', 80,
    ]);

    $this->assertEquals([0, 0], $result);
  }

  /**
   * Tests countIncompleteBundles with incomplete translations.
   *
   * @covers ::countIncompleteBundles
   */
  public function testCountIncompleteBundlesWithIncomplete(): void {
    $results = [
      'node' => [
        'article' => [
          'language_counts' => [
            'en' => ['total' => 100],
            'es' => ['total' => 50],
          ],
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod('countIncompleteBundles', [
      $results, 'en', 80,
    ]);

    $this->assertEquals(1, $result[0]);
    $this->assertEquals(1, $result[1]);
  }

  /**
   * Tests countIncompleteBundles with complete translations.
   *
   * @covers ::countIncompleteBundles
   */
  public function testCountIncompleteBundlesAllComplete(): void {
    $results = [
      'node' => [
        'article' => [
          'language_counts' => [
            'en' => ['total' => 100],
            'es' => ['total' => 90],
          ],
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod('countIncompleteBundles', [
      $results, 'en', 80,
    ]);

    $this->assertEquals(1, $result[0]);
    $this->assertEquals(0, $result[1]);
  }

  /**
   * Tests hasMissingTranslations returns true when below threshold.
   *
   * @covers ::hasMissingTranslations
   */
  public function testHasMissingTranslationsTrue(): void {
    $languageCounts = [
      'en' => ['total' => 100],
      'es' => ['total' => 40],
    ];

    $result = $this->invokeProtectedMethod('hasMissingTranslations', [
      $languageCounts, 'en', 100, 80,
    ]);

    $this->assertTrue($result);
  }

  /**
   * Tests hasMissingTranslations returns false when above threshold.
   *
   * @covers ::hasMissingTranslations
   */
  public function testHasMissingTranslationsFalse(): void {
    $languageCounts = [
      'en' => ['total' => 100],
      'es' => ['total' => 90],
    ];

    $result = $this->invokeProtectedMethod('hasMissingTranslations', [
      $languageCounts, 'en', 100, 80,
    ]);

    $this->assertFalse($result);
  }

  /**
   * Tests hasMissingTranslations skips default language.
   *
   * @covers ::hasMissingTranslations
   */
  public function testHasMissingTranslationsSkipsDefault(): void {
    $languageCounts = [
      'en' => ['total' => 100],
    ];

    $result = $this->invokeProtectedMethod('hasMissingTranslations', [
      $languageCounts, 'en', 100, 80,
    ]);

    $this->assertFalse($result);
  }

  /**
   * Tests checkBundleInventoryIssue returns a warning for an empty bundle.
   *
   * @covers ::checkBundleInventoryIssue
   */
  public function testCheckBundleInventoryIssueEmpty(): void {
    $this->setUpEntityConfig();
    $data = [
      'label' => 'Page',
      'counts' => ['total' => 0, 'published' => 0, 'unpublished' => 0],
    ];

    $result = $this->invokeProtectedMethod('checkBundleInventoryIssue', [
      'node', 'page', $data, 1,
    ]);

    $this->assertIsArray($result);
    $this->assertEquals('warning', $result['severity']);
    $this->assertArrayHasKey('item', $result);
    $this->assertEquals('BUNDLE_EMPTY', $result['item']['code']);
  }

  /**
   * Tests that bundles allowed to be empty are acknowledged and not scored.
   *
   * @covers ::isBundleAllowedEmpty
   * @covers ::buildContentInventoryFile
   * @covers ::calculateEmptyBundleScore
   */
  public function testBundlesAllowedToBeEmpty(): void {
    $this->setUpEntityConfig(['empty_bundle_threshold' => 1, 'ignored_bundles' => "commerce_order:*\ncomment:comment"]);
    $empty = ['label' => 'Empty', 'counts' => ['total' => 0, 'published' => 0, 'unpublished' => 0]];
    $full = ['label' => 'Full', 'counts' => ['total' => 5, 'published' => 5, 'unpublished' => 0]];
    $results = [
      'commerce_order' => ['default' => $empty, 'recurring' => $empty],
      'comment' => ['comment' => $empty],
      'node' => ['page' => $empty, 'article' => $full],
    ];

    $file = $this->invokeProtectedMethod('buildContentInventoryFile', [$results]);
    $score = $this->invokeProtectedMethod('calculateEmptyBundleScore', [$results]);

    $severities = [];
    foreach ($file['results'] as $item) {
      $severities[$item['details']['entity_type'] . ':' . $item['details']['bundle']] = $item['severity'];
    }
    $this->assertSame([
      'commerce_order:default' => 'info',
      'commerce_order:recurring' => 'info',
      'comment:comment' => 'info',
      'node:page' => 'warning',
    ], $severities);
    $this->assertSame(1, $file['summary']['warnings']);
    $this->assertSame(0, $file['summary']['errors']);
    // Only node:page of the two node bundles is empty.
    $this->assertSame(50, $score['score']);
  }

  /**
   * Tests that entity types without storage are not analyzed.
   *
   * @covers ::getContentEntityTypes
   */
  public function testEntityTypesWithoutStorageAreSkipped(): void {
    $message = $this->createMock(EntityTypeInterface::class);
    $message->method('getGroup')->willReturn('content');
    $message->method('getStorageClass')->willReturn(ContentEntityNullStorage::class);
    $node = $this->createMock(EntityTypeInterface::class);
    $node->method('getGroup')->willReturn('content');
    $node->method('getStorageClass')->willReturn(SqlContentEntityStorage::class);
    $this->entityTypeManager->method('getDefinitions')->willReturn(['contact_message' => $message, 'node' => $node]);

    $this->assertSame(['node'], array_keys($this->invokeProtectedMethod('getContentEntityTypes')));
  }

  /**
   * Tests checkBundleInventoryIssue returns warning for unpublished-only.
   *
   * @covers ::checkBundleInventoryIssue
   */
  public function testCheckBundleInventoryIssueUnpublishedOnly(): void {
    $data = [
      'label' => 'Blog',
      'counts' => ['total' => 5, 'published' => 0, 'unpublished' => 5],
    ];

    $result = $this->invokeProtectedMethod('checkBundleInventoryIssue', [
      'node', 'blog', $data, 1,
    ]);

    $this->assertIsArray($result);
    $this->assertEquals('warning', $result['severity']);
    $this->assertEquals('BUNDLE_ALL_UNPUBLISHED', $result['item']['code']);
  }

  /**
   * Tests checkBundleInventoryIssue returns null for healthy bundle.
   *
   * @covers ::checkBundleInventoryIssue
   */
  public function testCheckBundleInventoryIssueHealthy(): void {
    $data = [
      'label' => 'Article',
      'counts' => ['total' => 10, 'published' => 8, 'unpublished' => 2],
    ];

    $result = $this->invokeProtectedMethod('checkBundleInventoryIssue', [
      'node', 'article', $data, 1,
    ]);

    $this->assertNull($result);
  }

  /**
   * Tests collectTranslationCoverageItems with no language data.
   *
   * @covers ::collectTranslationCoverageItems
   */
  public function testCollectTranslationCoverageItemsEmpty(): void {
    $results = [
      'node' => [
        'article' => ['language_counts' => []],
      ],
    ];

    $result = $this->invokeProtectedMethod('collectTranslationCoverageItems', [
      $results, 'en', 80,
    ]);

    $this->assertIsArray($result);
    $this->assertEmpty($result['items']);
    $this->assertEquals(0, $result['errors']);
    $this->assertEquals(0, $result['warnings']);
  }

  /**
   * Tests collectTranslationCoverageItems with incomplete translations.
   *
   * @covers ::collectTranslationCoverageItems
   */
  public function testCollectTranslationCoverageItemsWithIssues(): void {
    $results = [
      'node' => [
        'article' => [
          'label' => 'Article',
          'language_counts' => [
            'en' => ['total' => 100],
            'es' => ['total' => 30],
          ],
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod('collectTranslationCoverageItems', [
      $results, 'en', 80,
    ]);

    $this->assertNotEmpty($result['items']);
    $this->assertEquals(1, $result['errors']);
    $this->assertEquals(0, $result['warnings']);
  }

  /**
   * Tests processBundleTranslationCoverage with empty language counts.
   *
   * @covers ::processBundleTranslationCoverage
   */
  public function testProcessBundleTranslationCoverageEmpty(): void {
    $data = ['language_counts' => []];

    $result = $this->invokeProtectedMethod('processBundleTranslationCoverage', [
      'node', 'article', $data, 'en', 80,
    ]);

    $this->assertEmpty($result['items']);
    $this->assertEquals(0, $result['errors']);
  }

  /**
   * Tests processBundleTranslationCoverage with zero default count.
   *
   * @covers ::processBundleTranslationCoverage
   */
  public function testProcessBundleTranslationCoverageZeroDefault(): void {
    $data = [
      'language_counts' => [
        'en' => ['total' => 0],
        'es' => ['total' => 5],
      ],
    ];

    $result = $this->invokeProtectedMethod('processBundleTranslationCoverage', [
      'node', 'article', $data, 'en', 80,
    ]);

    $this->assertEmpty($result['items']);
  }

  /**
   * Tests processBundleTranslationCoverage with incomplete coverage.
   *
   * @covers ::processBundleTranslationCoverage
   */
  public function testProcessBundleTranslationCoverageIncomplete(): void {
    $data = [
      'label' => 'Article',
      'language_counts' => [
        'en' => ['total' => 100],
        'es' => ['total' => 40],
      ],
    ];

    $result = $this->invokeProtectedMethod('processBundleTranslationCoverage', [
      'node', 'article', $data, 'en', 80,
    ]);

    $this->assertNotEmpty($result['items']);
    $this->assertEquals(1, $result['errors']);
  }

  /**
   * Tests checkLanguagesCoverage with all languages above threshold.
   *
   * @covers ::checkLanguagesCoverage
   */
  public function testCheckLanguagesCoverageAllAbove(): void {
    $data = [
      'label' => 'Article',
      'language_counts' => [
        'en' => ['total' => 100],
        'es' => ['total' => 90],
        'fr' => ['total' => 85],
      ],
    ];

    $result = $this->invokeProtectedMethod('checkLanguagesCoverage', [
      'node', 'article', $data, 'en', 100, 80,
    ]);

    $this->assertEmpty($result['items']);
    $this->assertEquals(0, $result['errors']);
    $this->assertEquals(0, $result['warnings']);
  }

  /**
   * Tests checkLanguagesCoverage with languages below threshold.
   *
   * @covers ::checkLanguagesCoverage
   */
  public function testCheckLanguagesCoverageBelowThreshold(): void {
    $data = [
      'label' => 'Article',
      'language_counts' => [
        'en' => ['total' => 100],
        'es' => ['total' => 30],
        'fr' => ['total' => 60],
      ],
    ];

    $result = $this->invokeProtectedMethod('checkLanguagesCoverage', [
      'node', 'article', $data, 'en', 100, 80,
    ]);

    $this->assertCount(2, $result['items']);
    $this->assertEquals(1, $result['errors']);
    $this->assertEquals(1, $result['warnings']);
  }

  /**
   * Tests processLanguageCoverage returns null when above threshold.
   *
   * @covers ::processLanguageCoverage
   */
  public function testProcessLanguageCoverageAboveThreshold(): void {
    $result = $this->invokeProtectedMethod('processLanguageCoverage', [
      'node', 'article', 'Article', 'es', ['total' => 90], 100, 80,
    ]);

    $this->assertNull($result);
  }

  /**
   * Tests processLanguageCoverage returns error when below 50%.
   *
   * @covers ::processLanguageCoverage
   */
  public function testProcessLanguageCoverageError(): void {
    $result = $this->invokeProtectedMethod('processLanguageCoverage', [
      'node', 'article', 'Article', 'es', ['total' => 30], 100, 80,
    ]);

    $this->assertIsArray($result);
    $this->assertEquals('error', $result['severity']);
    $this->assertArrayHasKey('item', $result);
    $this->assertEquals('TRANSLATION_INCOMPLETE', $result['item']['code']);
  }

  /**
   * Tests processLanguageCoverage returns warning at threshold.
   *
   * @covers ::processLanguageCoverage
   */
  public function testProcessLanguageCoverageWarning(): void {
    $result = $this->invokeProtectedMethod('processLanguageCoverage', [
      'node', 'article', 'Article', 'es', ['total' => 60], 100, 80,
    ]);

    $this->assertIsArray($result);
    $this->assertEquals('warning', $result['severity']);
  }

  /**
   * Tests buildEntityTypeSummary builds correct structure.
   *
   * @covers ::buildEntityTypeSummary
   */
  public function testBuildEntityTypeSummary(): void {
    $this->setProtectedProperty('revisionCountsByBundle', [
      'node' => ['article' => 50, 'page' => 20],
    ]);

    $entityType = $this->createMockEntityType('node', 'Content', 'content', TRUE);

    $bundles = [
      'article' => [
        'label' => 'Article',
        'counts' => [
          'total' => 10,
          'published' => 8,
          'unpublished' => 2,
        ],
      ],
      'page' => [
        'label' => 'Page',
        'counts' => [
          'total' => 5,
          'published' => 5,
          'unpublished' => 0,
        ],
      ],
    ];

    $totals = [
      'entity_types' => 0,
      'bundles' => 0,
      'total_items' => 0,
      'published' => 0,
      'unpublished' => 0,
      'revisions' => 0,
    ];

    $result = $this->invokeProtectedMethod('buildEntityTypeSummary', [
      'node', $bundles, $entityType, &$totals,
    ]);

    $this->assertIsArray($result);
    $this->assertEquals('Content', $result['label']);
    $this->assertTrue($result['is_revisionable']);
    $this->assertArrayHasKey('article', $result['bundles']);
    $this->assertArrayHasKey('page', $result['bundles']);
    $this->assertEquals(15, $result['totals']['total']);
    $this->assertEquals(13, $result['totals']['published']);
    $this->assertEquals(2, $result['totals']['unpublished']);
    $this->assertEquals(70, $result['totals']['revisions']);
    $this->assertEquals(2, $totals['bundles']);
    $this->assertEquals(15, $totals['total_items']);
  }

  /**
   * Tests buildEntityTypeSummary with null entity type.
   *
   * @covers ::buildEntityTypeSummary
   */
  public function testBuildEntityTypeSummaryNullEntityType(): void {
    $this->setProtectedProperty('revisionCountsByBundle', []);

    $bundles = [
      'default' => [
        'label' => 'Default',
        'counts' => ['total' => 3, 'published' => 3, 'unpublished' => 0],
      ],
    ];

    $totals = [
      'entity_types' => 0,
      'bundles' => 0,
      'total_items' => 0,
      'published' => 0,
      'unpublished' => 0,
      'revisions' => 0,
    ];

    $result = $this->invokeProtectedMethod('buildEntityTypeSummary', [
      'custom_entity', $bundles, NULL, &$totals,
    ]);

    $this->assertEquals('custom_entity', $result['label']);
    $this->assertFalse($result['is_revisionable']);
  }

  /**
   * Tests buildBundleSummary builds correct structure.
   *
   * @covers ::buildBundleSummary
   */
  public function testBuildBundleSummary(): void {
    $this->setProtectedProperty('revisionCountsByBundle', [
      'node' => ['article' => 200],
    ]);

    $data = [
      'label' => 'Article',
      'counts' => [
        'total' => 50,
        'published' => 45,
        'unpublished' => 5,
      ],
    ];

    $result = $this->invokeProtectedMethod('buildBundleSummary', [
      'node', 'article', $data,
    ]);

    $this->assertIsArray($result);
    $this->assertEquals('Article', $result['label']);
    $this->assertEquals(50, $result['total']);
    $this->assertEquals(45, $result['published']);
    $this->assertEquals(5, $result['unpublished']);
    $this->assertEquals(200, $result['revisions']);
  }

  /**
   * Tests buildBundleSummary with no revision data.
   *
   * @covers ::buildBundleSummary
   */
  public function testBuildBundleSummaryNoRevisions(): void {
    $this->setProtectedProperty('revisionCountsByBundle', []);

    $data = [
      'label' => 'Page',
      'counts' => ['total' => 10, 'published' => 10, 'unpublished' => 0],
    ];

    $result = $this->invokeProtectedMethod('buildBundleSummary', [
      'node', 'page', $data,
    ]);

    $this->assertEquals(0, $result['revisions']);
  }

  /**
   * Tests accumulateBundleTotals updates both totals arrays.
   *
   * @covers ::accumulateBundleTotals
   */
  public function testAccumulateBundleTotals(): void {
    $entityTypeTotals = [
      'total' => 0,
      'published' => 0,
      'unpublished' => 0,
      'revisions' => 0,
    ];
    $globalTotals = [
      'entity_types' => 0,
      'bundles' => 0,
      'total_items' => 0,
      'published' => 0,
      'unpublished' => 0,
      'revisions' => 0,
    ];
    $bundleData = [
      'total' => 10,
      'published' => 8,
      'unpublished' => 2,
      'revisions' => 50,
    ];

    $this->invokeProtectedMethod('accumulateBundleTotals', [
      &$entityTypeTotals, &$globalTotals, $bundleData,
    ]);

    $this->assertEquals(10, $entityTypeTotals['total']);
    $this->assertEquals(8, $entityTypeTotals['published']);
    $this->assertEquals(2, $entityTypeTotals['unpublished']);
    $this->assertEquals(50, $entityTypeTotals['revisions']);

    $this->assertEquals(1, $globalTotals['bundles']);
    $this->assertEquals(10, $globalTotals['total_items']);
    $this->assertEquals(8, $globalTotals['published']);
    $this->assertEquals(2, $globalTotals['unpublished']);
    $this->assertEquals(50, $globalTotals['revisions']);
  }

  /**
   * Tests buildEntitySummaryText returns formatted text.
   *
   * @covers ::buildEntitySummaryText
   */
  public function testBuildEntitySummaryText(): void {
    $totals = [
      'entity_types' => 3,
      'bundles' => 10,
      'total_items' => 1500,
      'published' => 1200,
      'unpublished' => 300,
      'revisions' => 5000,
    ];

    $result = $this->invokeProtectedMethod('buildEntitySummaryText', [$totals]);

    $this->assertInstanceOf(TranslatableMarkup::class, $result);
    $text = (string) $result;
    $this->assertStringContainsString('3', $text);
    $this->assertStringContainsString('10', $text);
  }

  /**
   * Tests buildEntitySummaryText with empty totals.
   *
   * @covers ::buildEntitySummaryText
   */
  public function testBuildEntitySummaryTextEmpty(): void {
    $totals = [];

    $result = $this->invokeProtectedMethod('buildEntitySummaryText', [$totals]);

    $this->assertInstanceOf(TranslatableMarkup::class, $result);
  }

  /**
   * Tests buildEntitySummaryOverviewTable with data.
   *
   * @covers ::buildEntitySummaryOverviewTable
   */
  public function testBuildEntitySummaryOverviewTable(): void {
    $this->componentBuilder->method('header')
      ->willReturn(['#type' => 'header']);
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'row']);
    $this->componentBuilder->method('cell')
      ->willReturn(['#type' => 'cell']);
    $this->componentBuilder->method('itemName')
      ->willReturn('<span>Name</span>');
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);

    $entitySummary = [
      'node' => [
        'label' => 'Content',
        'is_revisionable' => TRUE,
        'bundles' => ['article' => [], 'page' => []],
        'totals' => [
          'total' => 15,
          'published' => 13,
          'unpublished' => 2,
          'revisions' => 100,
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod('buildEntitySummaryOverviewTable', [
      $entitySummary,
    ]);

    $this->assertIsArray($result);
    $this->assertEquals('table', $result['#type']);
  }

  /**
   * Tests buildEntityTypeBundleDetail returns empty for single bundle.
   *
   * @covers ::buildEntityTypeBundleDetail
   */
  public function testBuildEntityTypeBundleDetailSingleBundle(): void {
    $data = [
      'label' => 'Content',
      'is_revisionable' => TRUE,
      'bundles' => ['article' => ['total' => 10]],
    ];

    $result = $this->invokeProtectedMethod('buildEntityTypeBundleDetail', [
      'node', $data,
    ]);

    $this->assertEmpty($result);
  }

  /**
   * Tests buildEntityTypeBundleDetail builds table for multiple bundles.
   *
   * @covers ::buildEntityTypeBundleDetail
   */
  public function testBuildEntityTypeBundleDetailMultipleBundles(): void {
    $this->componentBuilder->method('header')
      ->willReturn(['#type' => 'header']);
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'row']);
    $this->componentBuilder->method('cell')
      ->willReturn(['#type' => 'cell']);
    $this->componentBuilder->method('itemName')
      ->willReturn('<span>Name</span>');
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);
    $this->componentBuilder->method('section')
      ->willReturn(['#type' => 'section']);

    $data = [
      'label' => 'Content',
      'is_revisionable' => TRUE,
      'bundles' => [
        'article' => [
          'label' => 'Article',
          'total' => 10,
          'published' => 8,
          'unpublished' => 2,
          'revisions' => 50,
        ],
        'page' => [
          'label' => 'Page',
          'total' => 5,
          'published' => 5,
          'unpublished' => 0,
          'revisions' => 20,
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod('buildEntityTypeBundleDetail', [
      'node', $data,
    ]);

    $this->assertIsArray($result);
    $this->assertEquals('section', $result['#type']);
  }

  /**
   * Tests buildEntityTypeBundleDetail without revisionable.
   *
   * @covers ::buildEntityTypeBundleDetail
   */
  public function testBuildEntityTypeBundleDetailNotRevisionable(): void {
    $this->componentBuilder->method('header')
      ->willReturn(['#type' => 'header']);
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'row']);
    $this->componentBuilder->method('cell')
      ->willReturn(['#type' => 'cell']);
    $this->componentBuilder->method('itemName')
      ->willReturn('<span>Name</span>');
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);
    $this->componentBuilder->method('section')
      ->willReturn(['#type' => 'section']);

    $data = [
      'label' => 'Custom Entity',
      'is_revisionable' => FALSE,
      'bundles' => [
        'type_a' => [
          'label' => 'Type A',
          'total' => 10,
          'published' => 10,
          'unpublished' => 0,
          'revisions' => 0,
        ],
        'type_b' => [
          'label' => 'Type B',
          'total' => 5,
          'published' => 5,
          'unpublished' => 0,
          'revisions' => 0,
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod('buildEntityTypeBundleDetail', [
      'custom_entity', $data,
    ]);

    $this->assertIsArray($result);
    $this->assertEquals('section', $result['#type']);
  }

  /**
   * Tests buildBundleDetailRow with revisionable entity.
   *
   * @covers ::buildBundleDetailRow
   */
  public function testBuildBundleDetailRowRevisionable(): void {
    $this->componentBuilder->method('itemName')
      ->willReturn('<span>Article</span>');
    $this->componentBuilder->method('cell')
      ->willReturn(['#type' => 'cell']);
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'row']);

    $bundleData = [
      'label' => 'Article',
      'total' => 10,
      'published' => 8,
      'unpublished' => 2,
      'revisions' => 50,
    ];

    $result = $this->invokeProtectedMethod('buildBundleDetailRow', [
      'article', $bundleData, TRUE,
    ]);

    $this->assertIsArray($result);
    $this->assertEquals('row', $result['#type']);
  }

  /**
   * Tests buildBundleDetailRow without revisionable entity.
   *
   * @covers ::buildBundleDetailRow
   */
  public function testBuildBundleDetailRowNotRevisionable(): void {
    $this->componentBuilder->method('itemName')
      ->willReturn('<span>Page</span>');
    $this->componentBuilder->method('cell')
      ->willReturn(['#type' => 'cell']);
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'row']);

    $bundleData = [
      'label' => 'Page',
      'total' => 5,
      'published' => 5,
      'unpublished' => 0,
    ];

    $result = $this->invokeProtectedMethod('buildBundleDetailRow', [
      'page', $bundleData, FALSE,
    ]);

    $this->assertIsArray($result);
    $this->assertEquals('row', $result['#type']);
  }

  /**
   * Tests buildEmptyRevisionTablesContent returns container.
   *
   * @covers ::buildEmptyRevisionTablesContent
   */
  public function testBuildEmptyRevisionTablesContent(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'message']);

    $result = $this->invokeProtectedMethod('buildEmptyRevisionTablesContent');

    $this->assertIsArray($result);
    $this->assertEquals('container', $result['#type']);
    $this->assertArrayHasKey('info', $result);
    $this->assertArrayHasKey('message', $result);
  }

  /**
   * Tests buildRevisionSizeSummaryText within threshold.
   *
   * @covers ::buildRevisionSizeSummaryText
   */
  public function testBuildRevisionSizeSummaryTextWithin(): void {
    $result = $this->invokeProtectedMethod('buildRevisionSizeSummaryText', [
      50.0, 100, FALSE,
    ]);

    $this->assertIsString($result);
    $this->assertStringContainsString('50.00', $result);
    $this->assertStringContainsString('100.00', $result);
  }

  /**
   * Tests buildRevisionSizeSummaryText exceeding threshold.
   *
   * @covers ::buildRevisionSizeSummaryText
   */
  public function testBuildRevisionSizeSummaryTextExceeds(): void {
    $result = $this->invokeProtectedMethod('buildRevisionSizeSummaryText', [
      200.0, 100, TRUE,
    ]);

    $this->assertIsString($result);
    $this->assertStringContainsString('200.00', $result);
  }

  /**
   * Tests buildRevisionTableHeaders returns array of headers.
   *
   * @covers ::buildRevisionTableHeaders
   */
  public function testBuildRevisionTableHeaders(): void {
    $this->componentBuilder->method('header')
      ->willReturn(['#type' => 'header']);

    $result = $this->invokeProtectedMethod('buildRevisionTableHeaders');

    $this->assertIsArray($result);
    $this->assertCount(2, $result);
  }

  /**
   * Tests buildRevisionStatusRow with exceeds threshold.
   *
   * @covers ::buildRevisionStatusRow
   */
  public function testBuildRevisionStatusRowExceeds(): void {
    $this->componentBuilder->method('cell')
      ->willReturn(['#type' => 'cell']);
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'row']);

    $result = $this->invokeProtectedMethod('buildRevisionStatusRow', [TRUE]);

    $this->assertIsArray($result);
    $this->assertEquals('row', $result['#type']);
  }

  /**
   * Tests buildRevisionStatusRow within threshold.
   *
   * @covers ::buildRevisionStatusRow
   */
  public function testBuildRevisionStatusRowWithin(): void {
    $this->componentBuilder->method('cell')
      ->willReturn(['#type' => 'cell']);
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'row']);

    $result = $this->invokeProtectedMethod('buildRevisionStatusRow', [FALSE]);

    $this->assertIsArray($result);
    $this->assertEquals('row', $result['#type']);
  }

  /**
   * Tests collectEntityTypeRevisionCounts with non-revisionable type.
   *
   * @covers ::collectEntityTypeRevisionCounts
   */
  public function testCollectEntityTypeRevisionCountsNotRevisionable(): void {
    $entityType = $this->createMock(EntityTypeInterface::class);
    $entityType->method('isRevisionable')->willReturn(FALSE);

    $this->setProtectedProperty('revisionCountsByBundle', []);

    $this->invokeProtectedMethod('collectEntityTypeRevisionCounts', [
      'custom_entity', $entityType,
    ]);

    $reflection = new \ReflectionClass($this->analyzer);
    $property = $reflection->getProperty('revisionCountsByBundle');
    $revisionCounts = $property->getValue($this->analyzer);

    $this->assertEmpty($revisionCounts);
  }

  /**
   * Tests collectEntityTypeRevisionCounts with missing revision table.
   *
   * @covers ::collectEntityTypeRevisionCounts
   */
  public function testCollectEntityTypeRevisionCountsMissingTable(): void {
    $entityType = $this->createMockEntityType('node', 'Content', 'content', TRUE);

    $schema = $this->createMock(Schema::class);
    $schema->method('tableExists')->willReturn(FALSE);
    $this->database->method('schema')->willReturn($schema);

    $this->setProtectedProperty('revisionCountsByBundle', []);

    $this->invokeProtectedMethod('collectEntityTypeRevisionCounts', [
      'node', $entityType,
    ]);

    $reflection = new \ReflectionClass($this->analyzer);
    $property = $reflection->getProperty('revisionCountsByBundle');
    $revisionCounts = $property->getValue($this->analyzer);

    $this->assertEmpty($revisionCounts);
  }

  /**
   * Tests collectEntityTypeRevisionCounts with valid tables and bundle key.
   *
   * @covers ::collectEntityTypeRevisionCounts
   * @covers ::queryRevisionCountsByBundle
   */
  public function testCollectEntityTypeRevisionCountsWithBundleKey(): void {
    $entityType = $this->createMockEntityType('node', 'Content', 'content', TRUE);

    $schema = $this->createMock(Schema::class);
    $schema->method('tableExists')->willReturn(TRUE);
    $this->database->method('schema')->willReturn($schema);

    $mockSelect = $this->createMock(Select::class);
    $mockSelect->method('fields')->willReturnSelf();
    $mockSelect->method('groupBy')->willReturnSelf();
    $mockSelect->method('addExpression')->willReturnSelf();
    $mockSelect->method('leftJoin')->willReturn('b');
    $mockSelect->method('addField')->willReturn('bundle');

    $rows = [
      (object) ['bundle' => 'article', 'revision_count' => 500, 'entity_count' => 100],
      (object) ['bundle' => 'page', 'revision_count' => 200, 'entity_count' => 150],
      // Revisions of entities without a base row.
      (object) ['bundle' => NULL, 'revision_count' => 30, 'entity_count' => 1],
    ];
    $mockSelect->method('execute')->willReturn(new \ArrayIterator($rows));

    $this->database->method('select')->willReturn($mockSelect);

    $this->setProtectedProperty('revisionCountsByBundle', []);

    $this->invokeProtectedMethod('collectEntityTypeRevisionCounts', [
      'node', $entityType,
    ]);

    $reflection = new \ReflectionClass($this->analyzer);
    $property = $reflection->getProperty('revisionCountsByBundle');
    $revisionCounts = $property->getValue($this->analyzer);

    $this->assertArrayHasKey('node', $revisionCounts);
    $this->assertEquals(500, $revisionCounts['node']['article']);
    $this->assertEquals(200, $revisionCounts['node']['page']);
    $this->assertCount(2, $revisionCounts['node']);
    // 500 revisions of 100 articles: one article has at most 401.
    $this->assertSame(['node' => 401], $reflection->getProperty('maxRevisionsPerEntity')->getValue($this->analyzer));
  }

  /**
   * Tests queryRevisionCountsByBundle without bundle key.
   *
   * @covers ::queryRevisionCountsByBundle
   */
  public function testQueryRevisionCountsByBundleNoBundleKey(): void {
    $entityType = $this->createMock(EntityTypeInterface::class);
    $entityType->method('isRevisionable')->willReturn(TRUE);
    $entityType->method('getRevisionTable')->willReturn('custom_revision');
    $entityType->method('getBaseTable')->willReturn('custom_entity');
    $entityType->method('getKey')->willReturnCallback(function ($key) {
      return match ($key) {
        'id' => 'id',
        'revision' => 'revision_id',
        'bundle' => FALSE,
        default => $key,
      };
    });

    $schema = $this->createMock(Schema::class);
    $schema->method('tableExists')->willReturn(TRUE);
    $this->database->method('schema')->willReturn($schema);

    $mockSelect = $this->createMock(Select::class);
    $mockSelect->method('addExpression')->willReturnSelf();
    $mockSelect->method('execute')->willReturn(new \ArrayIterator([
      (object) ['revision_count' => '1000', 'entity_count' => '10'],
    ]));

    $this->database->method('select')->willReturn($mockSelect);

    $this->setProtectedProperty('revisionCountsByBundle', []);

    $this->invokeProtectedMethod('collectEntityTypeRevisionCounts', [
      'custom_entity', $entityType,
    ]);

    $reflection = new \ReflectionClass($this->analyzer);
    $property = $reflection->getProperty('revisionCountsByBundle');
    $revisionCounts = $property->getValue($this->analyzer);

    $this->assertArrayHasKey('custom_entity', $revisionCounts);
    $this->assertEquals(1000, $revisionCounts['custom_entity']['custom_entity']);
    $this->assertSame(['custom_entity' => 991], $reflection->getProperty('maxRevisionsPerEntity')->getValue($this->analyzer));
  }

  /**
   * Tests buildRevisionTableSizesContent with table data.
   *
   * @covers ::buildRevisionTableSizesContent
   */
  public function testBuildRevisionTableSizesContentWithData(): void {
    $this->setUpEntityConfig(['revision_table_size_threshold_mb' => 100]);

    $this->componentBuilder->method('header')
      ->willReturn(['#type' => 'header']);
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'row']);
    $this->componentBuilder->method('cell')
      ->willReturn(['#type' => 'cell']);
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);

    $files = [
      'revision_table_sizes' => [
        'table_sizes' => [
          'tables' => [
            'node_revision' => [
              'size_mb' => 50.0,
              'size_bytes' => 52428800,
            ],
          ],
          'total_size_mb' => 50.0,
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod('buildRevisionTableSizesContent', [$files]);

    $this->assertIsArray($result);
    $this->assertEquals('container', $result['#type']);
    $this->assertArrayHasKey('summary', $result);
    $this->assertArrayHasKey('table', $result);
  }

  /**
   * Tests buildEntitySummaryContent with empty data.
   *
   * @covers ::buildEntitySummaryContent
   */
  public function testBuildEntitySummaryContentEmpty(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'message']);

    $files = [
      'entity_summary' => [
        'entity_summary' => [],
        'totals' => [],
      ],
    ];

    $result = $this->invokeProtectedMethod('buildEntitySummaryContent', [$files]);

    $this->assertIsArray($result);
    $this->assertEquals('container', $result['#type']);
    $this->assertArrayHasKey('message', $result);
  }

  /**
   * Tests buildEntitySummaryContent with entity data.
   *
   * @covers ::buildEntitySummaryContent
   */
  public function testBuildEntitySummaryContentWithData(): void {
    $this->componentBuilder->method('header')
      ->willReturn(['#type' => 'header']);
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'row']);
    $this->componentBuilder->method('cell')
      ->willReturn(['#type' => 'cell']);
    $this->componentBuilder->method('itemName')
      ->willReturn('<span>Name</span>');
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);
    $this->componentBuilder->method('section')
      ->willReturn(['#type' => 'section']);

    $files = [
      'entity_summary' => [
        'entity_summary' => [
          'node' => [
            'label' => 'Content',
            'is_revisionable' => TRUE,
            'bundles' => [
              'article' => [
                'label' => 'Article',
                'total' => 10,
                'published' => 8,
                'unpublished' => 2,
                'revisions' => 50,
              ],
              'page' => [
                'label' => 'Page',
                'total' => 5,
                'published' => 5,
                'unpublished' => 0,
                'revisions' => 20,
              ],
            ],
            'totals' => [
              'total' => 15,
              'published' => 13,
              'unpublished' => 2,
              'revisions' => 70,
            ],
          ],
        ],
        'totals' => [
          'entity_types' => 1,
          'bundles' => 2,
          'total_items' => 15,
          'published' => 13,
          'unpublished' => 2,
          'revisions' => 70,
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod('buildEntitySummaryContent', [$files]);

    $this->assertIsArray($result);
    $this->assertEquals('container', $result['#type']);
    $this->assertArrayHasKey('summary', $result);
    $this->assertArrayHasKey('overview_table', $result);
    $this->assertArrayHasKey('bundle_detail_node', $result);
  }

  /**
   * Tests buildTranslationCoverageContent with multilingual and results.
   *
   * @covers ::buildTranslationCoverageContent
   */
  public function testBuildTranslationCoverageContentMultilingual(): void {
    $this->languageManager = $this->createMock(LanguageManagerInterface::class);
    $this->languageManager->method('getLanguages')
      ->willReturn([
        'en' => new Language(['id' => 'en']),
        'es' => new Language(['id' => 'es']),
      ]);
    $this->setProtectedProperty('languageManager', $this->languageManager);

    $this->componentBuilder->method('buildIssueListFromResults')
      ->willReturn(['#type' => 'issue_list']);

    $files = [
      'translation_coverage' => [
        'results' => [
          [
            'severity' => 'warning',
            'code' => 'TRANSLATION_INCOMPLETE',
            'message' => 'Article: es has 50% coverage',
            'details' => [
              'entity_type' => 'node',
              'bundle' => 'article',
              'bundle_label' => 'Article',
              'language' => 'es',
              'percentage' => 50,
            ],
          ],
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod('buildTranslationCoverageContent', [$files]);

    $this->assertIsArray($result);
    $this->assertEquals('issue_list', $result['#type']);
  }

  /**
   * Tests buildTranslationCoverageContent with full coverage.
   *
   * @covers ::buildTranslationCoverageContent
   */
  public function testBuildTranslationCoverageContentFullCoverage(): void {
    $this->languageManager = $this->createMock(LanguageManagerInterface::class);
    $this->languageManager->method('getLanguages')
      ->willReturn([
        'en' => new Language(['id' => 'en']),
        'es' => new Language(['id' => 'es']),
      ]);
    $this->setProtectedProperty('languageManager', $this->languageManager);

    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'message']);

    $files = [
      'translation_coverage' => [
        'results' => [],
      ],
    ];

    $result = $this->invokeProtectedMethod('buildTranslationCoverageContent', [$files]);

    $this->assertIsArray($result);
    $this->assertEquals('container', $result['#type']);
    $this->assertArrayHasKey('message', $result);
  }

  /**
   * Tests getRevisionTableSizes queries database when not cached.
   *
   * @covers ::getRevisionTableSizes
   */
  public function testGetRevisionTableSizesNotCached(): void {
    $this->setProtectedProperty('revisionTableData', NULL);
    $this->database->method('driver')->willReturn('pgsql');

    $result = $this->invokeProtectedMethod('getRevisionTableSizes');

    $this->assertIsArray($result);
    $this->assertArrayHasKey('total_size_bytes', $result);
    $this->assertArrayHasKey('total_size_mb', $result);
    $this->assertArrayHasKey('tables', $result);
    $this->assertEquals(0, $result['total_size_bytes']);
    $this->assertEquals(0.0, $result['total_size_mb']);
  }

  /**
   * Tests queryRevisionTableSizes handles exception.
   *
   * @covers ::queryRevisionTableSizes
   */
  public function testQueryRevisionTableSizesException(): void {
    $this->database->method('driver')->willReturn('mysql');
    $this->database->method('query')
      ->willThrowException(new \Exception('Query failed'));

    $result = $this->invokeProtectedMethod('queryRevisionTableSizes');

    $this->assertIsArray($result);
    $this->assertCount(2, $result);
    $this->assertEmpty($result[0]);
    $this->assertEquals(0, $result[1]);
  }

  /**
   * Tests buildCheckContent dispatches to revision_table_sizes.
   *
   * @covers ::buildCheckContent
   * @covers ::buildRevisionTableSizesContent
   */
  public function testBuildCheckContentRevisionTableSizesWithData(): void {
    $this->setUpEntityConfig(['revision_table_size_threshold_mb' => 100]);

    $this->componentBuilder->method('header')
      ->willReturn(['#type' => 'header']);
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'row']);
    $this->componentBuilder->method('cell')
      ->willReturn(['#type' => 'cell']);
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);

    $data = [
      '_files' => [
        'revision_table_sizes' => [
          'table_sizes' => [
            'tables' => [
              'node_revision' => [
                'size_mb' => 50.0,
                'size_bytes' => 52428800,
              ],
            ],
            'total_size_mb' => 50.0,
          ],
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent('revision_table_sizes', $data);
    /** @var mixed $result */
    $this->assertIsArray($result);
    $this->assertEquals('container', $result['#type']);
    $this->assertArrayHasKey('table', $result);
  }

  /**
   * Tests buildCheckContent dispatches to translation_coverage correctly.
   *
   * @covers ::buildCheckContent
   * @covers ::buildTranslationCoverageContent
   */
  public function testBuildCheckContentTranslationCoverageMultilingual(): void {
    $this->languageManager = $this->createMock(LanguageManagerInterface::class);
    $this->languageManager->method('getLanguages')
      ->willReturn([
        'en' => new Language(['id' => 'en']),
        'fr' => new Language(['id' => 'fr']),
      ]);
    $this->setProtectedProperty('languageManager', $this->languageManager);

    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'message']);

    $data = [
      '_files' => [
        'translation_coverage' => [
          'results' => [],
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent('translation_coverage', $data);
    /** @var mixed $result */
    $this->assertIsArray($result);
    $this->assertEquals('container', $result['#type']);
  }

  /**
   * Tests a bundle label is plain text in the message and escaped once.
   *
   * @covers ::checkBundleInventoryIssue
   * @covers ::buildRevisionAnalysisIssueItem
   */
  public function testLabelsAreNotDoubleEscaped(): void {
    $label = 'Tom & "Jerry" <b>\'s';
    $this->setUpEntityConfig();

    $issue = $this->invokeProtectedMethod('checkBundleInventoryIssue', [
      'node',
      'article',
      ['label' => $label, 'counts' => ['total' => 0]],
      1,
    ]);
    $this->assertSame('Tom & "Jerry" <b>\'s has no content (0 items)', $issue['item']['message']);

    $item = $this->invokeProtectedMethod('buildRevisionAnalysisIssueItem', [
      [
        'severity' => 'warning',
        'code' => 'REVISION_EXCESSIVE',
        'details' => [
          'entity_type' => 'node',
          'bundle' => 'article',
          'label' => $label,
          'revision_count' => 5,
          'entity_id' => 1,
        ],
      ],
      $this->componentBuilder,
    ]);
    // The issue template prints the label with {{ }}, which escapes strings
    // and leaves markup objects as they are.
    $rendered = $item['label'] instanceof MarkupInterface ? (string) $item['label'] : Html::escape($item['label']);
    $this->assertSame('Tom &amp; &quot;Jerry&quot; &lt;b&gt;&#039;s (5 revisions)', $rendered);
  }

}
