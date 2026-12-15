<?php

declare(strict_types=1);

namespace Drupal\Tests\audit_fields\Unit\Plugin\AuditAnalyzer;

use Drupal\Core\Entity\Display\EntityFormDisplayInterface;
use Drupal\audit\Service\AuditComponentBuilder;
use Drupal\audit_fields\Plugin\AuditAnalyzer\FieldsAnalyzer;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\Entity\Display\EntityViewDisplayInterface;
use Drupal\Core\Entity\EntityDisplayRepositoryInterface;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeBundleInfoInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\field\FieldConfigInterface;
use Drupal\Tests\UnitTestCase;
use Drupal\Tests\audit\Unit\AnalyzerReflectionTrait;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Unit tests for FieldsAnalyzer plugin.
 *
 * Tests the analysis of entity fields, bundles, view modes, form modes,
 * and field visibility across displays.
 *
 * @coversDefaultClass \Drupal\audit_fields\Plugin\AuditAnalyzer\FieldsAnalyzer
 * @group audit
 */
#[Group('audit')]
#[AllowMockObjectsWithoutExpectations]
class FieldsAnalyzerTest extends UnitTestCase {

  use AnalyzerReflectionTrait;

  /**
   * The mocked entity type manager.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected $entityTypeManager;

  /**
   * The mocked entity field manager.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\Core\Entity\EntityFieldManagerInterface
   */
  protected $entityFieldManager;

  /**
   * The mocked entity type bundle info.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\Core\Entity\EntityTypeBundleInfoInterface
   */
  protected $entityTypeBundleInfo;

  /**
   * The mocked entity display repository.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\Core\Entity\EntityDisplayRepositoryInterface
   */
  protected $entityDisplayRepository;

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
   * @var \Drupal\audit_fields\Plugin\AuditAnalyzer\FieldsAnalyzer
   */
  protected $analyzer;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->entityTypeManager = $this->createMock(EntityTypeManagerInterface::class);
    $this->entityFieldManager = $this->createMock(EntityFieldManagerInterface::class);
    $this->entityTypeBundleInfo = $this->createMock(EntityTypeBundleInfoInterface::class);
    $this->entityDisplayRepository = $this->createMock(EntityDisplayRepositoryInterface::class);
    $this->configFactory = $this->createMock(ConfigFactoryInterface::class);
    $this->componentBuilder = $this->createMock(AuditComponentBuilder::class);
    $this->componentBuilder->method('explanation')
      ->willReturnCallback(fn(array $parts): array => [
        '#theme' => 'audit_explanation',
        '#parts' => $parts,
      ]);

    $plugin_definition = [
      'id' => 'fields',
      'label' => 'Fields Audit',
      'description' => 'Analyzes entity types, bundles, fields, and display configurations.',
      'menu_title' => 'Fields',
      'output_directory' => 'fields',
      'weight' => 2,
    ];

    $this->analyzer = new FieldsAnalyzer(
      [],
      'fields',
      $plugin_definition,
    );

    // Inject dependencies via reflection.
    $this->setProtectedProperty('entityTypeManager', $this->entityTypeManager);
    $this->setProtectedProperty('entityFieldManager', $this->entityFieldManager);
    $this->setProtectedProperty('entityTypeBundleInfo', $this->entityTypeBundleInfo);
    $this->setProtectedProperty('entityDisplayRepository', $this->entityDisplayRepository);
    $this->setProtectedProperty('configFactory', $this->configFactory);
    $this->setProtectedProperty('ui', $this->componentBuilder);

    // Set up string translation using UnitTestCase helper.
    /** @var \Drupal\Core\StringTranslation\TranslationInterface $translation_stub */
    $translation_stub = $this->getStringTranslationStub();
    $this->analyzer->setStringTranslation($translation_stub);
  }

  /**
   * Flattens the parts of a mocked explanation into plain text.
   *
   * @param array<string, mixed> $explanation
   *   The render array returned by the mocked explanation().
   *
   * @return string
   *   The labels and texts of all parts, one per line.
   */
  protected function explanationText(array $explanation): string {
    $lines = [];
    array_walk_recursive($explanation['#parts'], function ($value, $key) use (&$lines): void {
      $lines[] = (is_string($key) ? $key . ' ' : '') . (string) $value;
    });
    return implode("\n", $lines);
  }

  /**
   * Creates a mock entity type.
   *
   * @param string $id
   *   The entity type ID.
   * @param string $label
   *   The entity type label.
   *
   * @return \PHPUnit\Framework\MockObject\MockObject&\Drupal\Core\Entity\EntityTypeInterface
   *   The mocked entity type.
   */
  protected function createMockEntityType(string $id, string $label): object {
    $entity_type = $this->createMock(EntityTypeInterface::class);
    $entity_type->method('getLabel')->willReturn($label);
    $entity_type->method('getGroup')->willReturn('content');
    return $entity_type;
  }

  /**
   * Creates a mock field definition.
   *
   * @param string $name
   *   The field name.
   * @param string $label
   *   The field label.
   * @param string $type
   *   The field type.
   *
   * @return \PHPUnit\Framework\MockObject\MockObject&\Drupal\field\FieldConfigInterface
   *   The mocked field definition.
   */
  protected function createMockFieldDefinition(string $name, string $label, string $type): object {
    $field = $this->createMock(FieldConfigInterface::class);
    $field->method('getLabel')->willReturn($label);
    $field->method('getType')->willReturn($type);
    $field->method('getName')->willReturn($name);
    $field->method('isRequired')->willReturn(FALSE);
    return $field;
  }

  /**
   * Sets up the config factory with given settings values.
   *
   * @param array<string, mixed> $values
   *   Configuration key-value pairs.
   */
  protected function setUpFieldsConfig(array $values = []): void {
    $config = $this->createMock(ImmutableConfig::class);
    $config->method('get')
      ->willReturnCallback(fn(string $key) => $values[$key] ?? NULL);

    $this->configFactory->method('get')
      ->with('audit_fields.settings')
      ->willReturn($config);
  }

  /**
   * Tests analyze with no content entity types.
   *
   * @covers ::analyze
   */
  public function testAnalyzeWithNoEntityTypes(): void {
    $this->setUpFieldsConfig();

    $this->entityTypeManager->method('getDefinitions')->willReturn([]);

    $result = $this->analyzer->analyze();

    $this->assertArrayHasKey('_files', $result);
    $this->assertArrayHasKey('score', $result);
    $this->assertArrayHasKey('stats', $result);
    $this->assertArrayHasKey('config', $result);

    // Verify score factors are present.
    $this->assertArrayHasKey('factors', $result['score']);
    $factors = $result['score']['factors'];
    $this->assertArrayHasKey('unused_fields', $factors);
    $this->assertArrayHasKey('field_visibility', $factors);
    $this->assertArrayHasKey('field_count', $factors);
    $this->assertArrayHasKey('view_modes', $factors);
    $this->assertArrayHasKey('form_modes', $factors);

    // With no data, all scores should be 100.
    $this->assertEquals(100, $factors['unused_fields']['score']);
    $this->assertEquals(100, $factors['field_count']['score']);
  }

  /**
   * Tests analyze with content entity types but no fields.
   *
   * @covers ::analyze
   */
  public function testAnalyzeWithEntityTypesNoFields(): void {
    $this->setUpFieldsConfig();

    $entity_type = $this->createMockEntityType('node', 'Content');

    $this->entityTypeManager->method('getDefinitions')
      ->willReturn(['node' => $entity_type]);

    $this->entityTypeBundleInfo->method('getBundleInfo')
      ->with('node')
      ->willReturn(['article' => ['label' => 'Article']]);

    $this->entityDisplayRepository->method('getViewModeOptions')
      ->with('node')
      ->willReturn(['default' => 'Default']);

    $this->entityDisplayRepository->method('getFormModeOptions')
      ->with('node')
      ->willReturn(['default' => 'Default']);

    // No fields.
    $this->entityFieldManager->method('getFieldDefinitions')
      ->willReturn([]);

    // Mock display storage.
    $display_storage = $this->createMock(EntityStorageInterface::class);
    $display = $this->createMock(EntityViewDisplayInterface::class);
    $display->method('status')->willReturn(TRUE);
    $display->method('getComponent')->willReturn(NULL);

    $display_storage->method('load')->willReturn($display);
    $this->entityTypeManager->method('getStorage')
      ->willReturnCallback(function ($type) use ($display_storage) {
        return $display_storage;
      });

    $result = $this->analyzer->analyze();

    $this->assertArrayHasKey('_files', $result);
    $this->assertArrayHasKey('inventory', $result['_files']);
    $this->assertEquals(1, $result['stats']['total_entity_types']);
    $this->assertEquals(1, $result['stats']['total_bundles']);
    $this->assertEquals(0, $result['stats']['total_fields']);
  }

  /**
   * Tests getAuditChecks returns expected structure.
   *
   * @covers ::getAuditChecks
   */
  public function testGetAuditChecks(): void {
    $checks = $this->analyzer->getAuditChecks();

    $expected_keys = [
      'unused_fields',
      'field_visibility',
      'field_count',
      'view_modes',
      'form_modes',
      'display_architecture',
      'inventory',
    ];

    foreach ($expected_keys as $key) {
      $this->assertArrayHasKey($key, $checks, "Missing check: $key");
      $this->assertArrayHasKey('label', $checks[$key]);
      $this->assertArrayHasKey('description', $checks[$key]);
      $this->assertArrayHasKey('file_key', $checks[$key]);
      $this->assertArrayHasKey('affects_score', $checks[$key]);
    }

    // Scoring checks should affect score.
    $this->assertTrue($checks['unused_fields']['affects_score']);
    $this->assertTrue($checks['field_visibility']['affects_score']);
    $this->assertTrue($checks['field_count']['affects_score']);
    $this->assertTrue($checks['view_modes']['affects_score']);
    $this->assertTrue($checks['form_modes']['affects_score']);

    // Informational sections do not affect score.
    $this->assertFalse($checks['display_architecture']['affects_score']);
    $this->assertFalse($checks['inventory']['affects_score']);
  }

  /**
   * Tests getAuditChecks score weights match SCORE_WEIGHTS.
   *
   * @covers ::getAuditChecks
   */
  public function testGetAuditChecksWeightsMatchConstants(): void {
    $checks = $this->analyzer->getAuditChecks();

    $this->assertEquals(30, $checks['unused_fields']['weight']);
    $this->assertEquals(15, $checks['orphaned_storage']['weight']);
    $this->assertEquals(15, $checks['field_visibility']['weight']);
    $this->assertEquals(20, $checks['field_count']['weight']);
    $this->assertEquals(7, $checks['missing_descriptions']['weight']);
    $this->assertEquals(8, $checks['view_modes']['weight']);
    $this->assertEquals(5, $checks['form_modes']['weight']);
    $this->assertEquals(0, $checks['display_architecture']['weight']);
    $this->assertEquals(0, $checks['inventory']['weight']);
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
   * Tests buildCheckContent for unused_fields with no issues.
   *
   * @covers ::buildCheckContent
   * @covers ::buildUnusedFieldsContent
   */
  public function testBuildCheckContentUnusedFieldsNoIssues(): void {
    $this->componentBuilder->method('buildIssueListFromResults')
      ->willReturn(['#type' => 'issue_list']);

    $data = [
      '_files' => [
        'unused_fields' => [
          'results' => [],
          'count' => 0,
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent('unused_fields', $data);
    $this->assertNotEmpty($result);
  }

  /**
   * Tests buildCheckContent for unused_fields with issues.
   *
   * @covers ::buildCheckContent
   * @covers ::buildUnusedFieldsContent
   * @covers ::buildUnusedFieldIssueItem
   */
  public function testBuildCheckContentUnusedFieldsWithIssues(): void {
    $this->componentBuilder->method('buildIssueListFromResults')
      ->willReturnCallback(function ($results, $message, $callback) {
        // Call the callback to test the issue item building.
        $item = $callback([
          'severity' => 'warning',
          'code' => 'FIELD_UNUSED',
          'message' => 'Field is not used',
          'details' => [
            'field_name' => 'field_unused',
            'field_label' => 'Unused Field',
            'field_type' => 'text',
            'entity_type' => 'node',
            'entity_type_label' => 'Content',
            'bundle' => 'article',
            'bundle_label' => 'Article',
          ],
        ], $this->componentBuilder);
        return ['#type' => 'issue_list', 'test_item' => $item];
      });

    $data = [
      '_files' => [
        'unused_fields' => [
          'results' => [
            [
              'severity' => 'warning',
              'code' => 'FIELD_UNUSED',
              'message' => 'Field is not used',
              'details' => [
                'field_name' => 'field_unused',
                'field_label' => 'Unused Field',
                'field_type' => 'text',
                'entity_type' => 'node',
                'entity_type_label' => 'Content',
                'bundle' => 'article',
                'bundle_label' => 'Article',
              ],
            ],
          ],
          'count' => 1,
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent('unused_fields', $data);
    $this->assertNotEmpty($result);
    $this->assertArrayHasKey('test_item', $result);
  }

  /**
   * Tests that site-derived labels reach the explanation as plain text.
   *
   * @covers ::buildUnusedFieldDescription
   */
  public function testUnusedFieldDescriptionEscapesSiteLabels(): void {
    $payload = '<img src="https://attacker.example/x.png">';

    $result = $this->invokeProtectedMethod('buildUnusedFieldDescription', [
      [
        'field_name' => 'field_x',
        'field_label' => $payload,
        'field_type' => 'text',
        'entity_type' => 'node',
        'entity_type_label' => 'Content',
        'bundle' => 'article',
        'bundle_label' => $payload,
      ],
    ]);

    // Site labels are passed as plain strings (not markup), so the
    // explanation template escapes them.
    $details = $result['#parts']['details'];
    $this->assertSame($payload . ' (article)', $details['Bundle:']);
    $this->assertSame($payload . ' (field_x)', $details['Field:']);
    $this->assertIsString($details['Bundle:']);
  }

  /**
   * Tests buildCheckContent for field_visibility with issues.
   *
   * @covers ::buildCheckContent
   * @covers ::buildFieldVisibilityContent
   * @covers ::buildVisibilityIssueItem
   */
  public function testBuildCheckContentFieldVisibilityWithIssues(): void {
    $this->componentBuilder->method('buildIssueListFromResults')
      ->willReturnCallback(function ($results, $message, $callback) {
        $item = $callback([
          'severity' => 'notice',
          'code' => 'FIELD_NOT_DISPLAYED',
          'message' => 'Field not displayed',
          'details' => [
            'field_name' => 'field_hidden',
            'field_label' => 'Hidden Field',
            'field_type' => 'text',
            'entity_type' => 'node',
            'entity_type_label' => 'Content',
            'bundle' => 'article',
            'bundle_label' => 'Article',
            'issue_type' => 'not_displayed',
          ],
        ], $this->componentBuilder);
        return ['#type' => 'issue_list', 'test_item' => $item];
      });

    $data = [
      '_files' => [
        'field_visibility' => [
          'results' => [
            [
              'severity' => 'notice',
              'code' => 'FIELD_NOT_DISPLAYED',
              'message' => 'Field not displayed',
              'details' => [
                'field_name' => 'field_hidden',
                'field_label' => 'Hidden Field',
                'field_type' => 'text',
                'entity_type' => 'node',
                'entity_type_label' => 'Content',
                'bundle' => 'article',
                'bundle_label' => 'Article',
                'issue_type' => 'not_displayed',
              ],
            ],
          ],
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent('field_visibility', $data);
    $this->assertNotEmpty($result);
    $this->assertArrayHasKey('test_item', $result);
  }

  /**
   * Tests buildCheckContent for field_count with issues.
   *
   * @covers ::buildCheckContent
   * @covers ::buildFieldCountContent
   */
  public function testBuildCheckContentFieldCountWithIssues(): void {
    $this->componentBuilder->method('buildIssueListFromResults')
      ->willReturnCallback(function ($results, $message, $callback) {
        $item = $callback([
          'severity' => 'warning',
          'code' => 'FIELDS_OVER_LIMIT',
          'message' => 'Bundle has too many fields',
          'details' => [
            'entity_type' => 'node',
            'entity_type_label' => 'Content',
            'bundle' => 'article',
            'bundle_label' => 'Article',
            'field_count' => 35,
            'limit' => 30,
            'error_threshold' => 36,
            'severity_level' => 'warning',
          ],
        ], $this->componentBuilder);
        return ['#type' => 'issue_list', 'test_item' => $item];
      });

    $data = [
      '_files' => [
        'field_count' => [
          'results' => [
            [
              'severity' => 'warning',
              'code' => 'FIELDS_OVER_LIMIT',
              'message' => 'Bundle has too many fields',
              'details' => [
                'entity_type' => 'node',
                'entity_type_label' => 'Content',
                'bundle' => 'article',
                'bundle_label' => 'Article',
                'field_count' => 35,
                'limit' => 30,
                'error_threshold' => 36,
                'severity_level' => 'warning',
              ],
            ],
          ],
          'limits' => ['fields' => 30],
          'error_thresholds' => ['fields' => 36],
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent('field_count', $data);
    $this->assertNotEmpty($result);
    $this->assertArrayHasKey('test_item', $result);
  }

  /**
   * Tests buildConfigurationForm returns expected form elements.
   *
   * @covers ::buildConfigurationForm
   */
  public function testBuildConfigurationForm(): void {
    $form = $this->analyzer->buildConfigurationForm([]);

    $this->assertArrayHasKey('max_fields_per_bundle', $form);
    $this->assertEquals('number', $form['max_fields_per_bundle']['#type']);
    $this->assertEquals(30, $form['max_fields_per_bundle']['#default_value']);

    $this->assertArrayHasKey('max_view_modes', $form);
    $this->assertEquals('number', $form['max_view_modes']['#type']);
    $this->assertEquals(5, $form['max_view_modes']['#default_value']);

    $this->assertArrayHasKey('max_form_modes', $form);
    $this->assertEquals('number', $form['max_form_modes']['#type']);
    $this->assertEquals(2, $form['max_form_modes']['#default_value']);
  }

  /**
   * Tests buildConfigurationForm uses provided config values.
   *
   * @covers ::buildConfigurationForm
   */
  public function testBuildConfigurationFormUsesProvidedConfig(): void {
    $config = [
      'max_fields_per_bundle' => 25,
      'max_view_modes' => 8,
      'max_form_modes' => 3,
    ];

    $form = $this->analyzer->buildConfigurationForm($config);

    $this->assertEquals(25, $form['max_fields_per_bundle']['#default_value']);
    $this->assertEquals(8, $form['max_view_modes']['#default_value']);
    $this->assertEquals(3, $form['max_form_modes']['#default_value']);
  }

  /**
   * Tests buildConfigurationForm offers the fields allowed to be hidden.
   *
   * @covers ::buildConfigurationForm
   */
  public function testBuildConfigurationFormIgnoredFields(): void {
    $form = $this->analyzer->buildConfigurationForm([]);
    $this->assertSame('textarea', $form['ignored_fields']['#type']);
    $this->assertSame('', $form['ignored_fields']['#default_value']);

    $form = $this->analyzer->buildConfigurationForm(['ignored_fields' => 'node:article:field_color']);
    $this->assertSame('node:article:field_color', $form['ignored_fields']['#default_value']);
  }

  /**
   * Tests calculateScores with perfect data (no issues).
   *
   * @covers ::calculateScores
   * @covers ::calculateStats
   */
  public function testCalculateScoresWithPerfectData(): void {
    $inventory = [
      'entity_types' => [
        'node' => [
          'bundles' => [
            'article' => [
              'stats' => [
                'field_count' => 10,
                'hidden_in_all_view_modes' => 0,
                'hidden_in_all_form_modes' => 0,
              ],
              'fields' => [],
              'view_modes' => ['default' => 'Default'],
              'form_modes' => ['default' => 'Default'],
            ],
          ],
          'view_modes' => ['default' => 'Default'],
          'form_modes' => ['default' => 'Default'],
        ],
      ],
      'totals' => [
        'entity_types' => 1,
        'bundles' => 1,
        'fields' => 10,
      ],
    ];

    $config = [
      'limits' => [
        'fields' => 30,
        'view_modes' => 5,
        'form_modes' => 2,
      ],
      'error_thresholds' => [
        'fields' => 36,
        'view_modes' => 6,
        'form_modes' => 2,
      ],
    ];

    $result = $this->invokeProtectedMethod('calculateScores', [$inventory, $config]);

    $this->assertArrayHasKey('factors', $result);
    $factors = $result['factors'];

    // All scores should be 100 with perfect data.
    $this->assertEquals(100, $factors['unused_fields']['score']);
    $this->assertEquals(100, $factors['field_visibility']['score']);
    $this->assertEquals(100, $factors['field_count']['score']);
    $this->assertEquals(100, $factors['view_modes']['score']);
    $this->assertEquals(100, $factors['form_modes']['score']);
  }

  /**
   * Tests calculateScores with field count issues.
   *
   * @covers ::calculateScores
   * @covers ::calculateStats
   */
  public function testCalculateScoresWithFieldCountIssues(): void {
    $inventory = [
      'entity_types' => [
        'node' => [
          'bundles' => [
            'article' => [
              'stats' => [
    // Over limit (30) and critical (36).
                'field_count' => 40,
                'hidden_in_all_view_modes' => 0,
                'hidden_in_all_form_modes' => 0,
              ],
              'fields' => [],
              'view_modes' => ['default' => 'Default', 'teaser' => 'Teaser', 'full' => 'Full'],
              'form_modes' => ['default' => 'Default'],
            ],
          ],
          'view_modes' => ['default' => 'Default', 'teaser' => 'Teaser', 'full' => 'Full'],
          'form_modes' => ['default' => 'Default'],
        ],
      ],
      'totals' => [
        'entity_types' => 1,
        'bundles' => 1,
        'fields' => 40,
      ],
    ];

    $config = [
      'limits' => [
        'fields' => 30,
        'view_modes' => 5,
        'form_modes' => 2,
      ],
      'error_thresholds' => [
        'fields' => 36,
        'view_modes' => 6,
        'form_modes' => 2,
      ],
    ];

    $result = $this->invokeProtectedMethod('calculateScores', [$inventory, $config]);

    $factors = $result['factors'];

    // Field count critical issue: -25 penalty.
    $this->assertEquals(75, $factors['field_count']['score']);

    // View modes over limit (3 > 5? No, 3 is not > 5). Should be 100.
    $this->assertEquals(100, $factors['view_modes']['score']);
  }

  /**
   * Tests calculateScores with unused fields penalty.
   *
   * @covers ::calculateScores
   * @covers ::calculateStats
   */
  public function testCalculateScoresWithUnusedFields(): void {
    $this->setUpFieldsConfig();

    $inventory = [
      'entity_types' => [
        'node' => [
          'bundles' => [
            'article' => [
              'stats' => [
                'field_count' => 15,
                'hidden_in_all_view_modes' => 0,
                'hidden_in_all_form_modes' => 0,
              ],
              'fields' => [
                'field_unused' => [
                  'hidden_in_all_view_modes' => TRUE,
                  'hidden_in_all_form_modes' => TRUE,
                ],
              ],
              'view_modes' => ['default' => 'Default'],
              'form_modes' => ['default' => 'Default'],
            ],
          ],
          'view_modes' => ['default' => 'Default'],
          'form_modes' => ['default' => 'Default'],
        ],
      ],
      'totals' => [
        'entity_types' => 1,
        'bundles' => 1,
        'fields' => 15,
      ],
    ];

    $config = [
      'limits' => [
        'fields' => 30,
        'view_modes' => 5,
        'form_modes' => 2,
      ],
      'error_thresholds' => [
        'fields' => 36,
        'view_modes' => 6,
        'form_modes' => 2,
      ],
    ];

    $result = $this->invokeProtectedMethod('calculateScores', [$inventory, $config]);

    $factors = $result['factors'];

    // 1 unused field: 100 - 10 = 90.
    $this->assertEquals(90, $factors['unused_fields']['score']);
  }

  /**
   * Tests getLimitsAndThresholds returns correct values.
   *
   * @covers ::getLimitsAndThresholds
   * @covers ::getConfig
   */
  public function testGetLimitsAndThresholds(): void {
    $this->setUpFieldsConfig([
      'max_fields_per_bundle' => 25,
      'max_view_modes' => 8,
      'max_form_modes' => 3,
    ]);

    $result = $this->invokeProtectedMethod('getLimitsAndThresholds', []);

    $this->assertArrayHasKey('limits', $result);
    $this->assertArrayHasKey('error_thresholds', $result);

    $this->assertEquals(25, $result['limits']['fields']);
    $this->assertEquals(8, $result['limits']['view_modes']);
    $this->assertEquals(3, $result['limits']['form_modes']);

    // Error thresholds are limit * 1.2 (floored).
    // floor(25 * 1.2) = 30.
    $this->assertEquals(30, $result['error_thresholds']['fields']);
    // floor(8 * 1.2) = 9.
    $this->assertEquals(9, $result['error_thresholds']['view_modes']);
    // floor(3 * 1.2) = 3.
    $this->assertEquals(3, $result['error_thresholds']['form_modes']);
  }

  /**
   * Tests getLimitsAndThresholds uses defaults when no config.
   *
   * @covers ::getLimitsAndThresholds
   */
  public function testGetLimitsAndThresholdsDefaults(): void {
    $this->setUpFieldsConfig([]);

    $result = $this->invokeProtectedMethod('getLimitsAndThresholds', []);

    $this->assertEquals(30, $result['limits']['fields']);
    $this->assertEquals(5, $result['limits']['view_modes']);
    $this->assertEquals(2, $result['limits']['form_modes']);

    $this->assertEquals(36, $result['error_thresholds']['fields']);
    $this->assertEquals(6, $result['error_thresholds']['view_modes']);
    $this->assertEquals(2, $result['error_thresholds']['form_modes']);
  }

  /**
   * Tests analyzeBundleFields with no fields.
   *
   * @covers ::analyzeBundleFields
   */
  public function testAnalyzeBundleFieldsEmpty(): void {
    $this->entityFieldManager->method('getFieldDefinitions')
      ->with('node', 'article')
      ->willReturn([]);

    $result = $this->invokeProtectedMethod('analyzeBundleFields', [
      'node', 'article', ['label' => 'Article'], ['default' => 'Default'], ['default' => 'Default'],
    ]);

    $this->assertEquals('Article', $result['label']);
    $this->assertEmpty($result['fields']);
    $this->assertEquals(0, $result['stats']['field_count']);
    $this->assertEquals(0, $result['stats']['hidden_in_all_view_modes']);
    $this->assertEquals(0, $result['stats']['hidden_in_all_form_modes']);
  }

  /**
   * Tests buildCompleteInventory with no entity types.
   *
   * @covers ::buildCompleteInventory
   * @covers ::getContentEntityTypes
   */
  public function testBuildCompleteInventoryEmpty(): void {
    $this->entityTypeManager->method('getDefinitions')->willReturn([]);

    $result = $this->invokeProtectedMethod('buildCompleteInventory', []);

    $this->assertArrayHasKey('entity_types', $result);
    $this->assertArrayHasKey('totals', $result);
    $this->assertEquals(0, $result['totals']['entity_types']);
    $this->assertEquals(0, $result['totals']['bundles']);
    $this->assertEquals(0, $result['totals']['fields']);
  }

  /**
   * Tests buildDisplayArchitectureContent with empty data.
   *
   * @covers ::buildDisplayArchitectureContent
   */
  public function testBuildDisplayArchitectureContentEmpty(): void {
    $files = [
      'display_architecture' => [
        'architecture' => [],
      ],
    ];

    $result = $this->invokeProtectedMethod('buildDisplayArchitectureContent', [$files]);

    $this->assertArrayHasKey('#type', $result);
    $this->assertEquals('container', $result['#type']);
    $this->assertArrayHasKey('info', $result);
    $this->assertArrayHasKey('message', $result);
  }

  /**
   * Tests buildFormModesContent with no issues.
   *
   * @covers ::buildFormModesContent
   */
  public function testBuildFormModesContentNoIssues(): void {
    $this->componentBuilder->method('buildIssueListFromResults')
      ->willReturn(['#type' => 'issue_list']);

    $files = [
      'form_modes' => [
        'results' => [],
        'limits' => ['form_modes' => 2],
      ],
    ];

    $result = $this->invokeProtectedMethod('buildFormModesContent', [$files]);

    $this->assertNotEmpty($result);
  }

  /**
   * Tests buildInventoryContent with empty data.
   *
   * @covers ::buildInventoryContent
   */
  public function testBuildInventoryContentEmpty(): void {
    $files = [
      'inventory' => [
        'entity_types' => [],
        'totals' => [
          'entity_types' => 0,
          'bundles' => 0,
          'fields' => 0,
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod('buildInventoryContent', [$files]);

    $this->assertArrayHasKey('#type', $result);
    $this->assertEquals('container', $result['#type']);
    $this->assertArrayHasKey('info', $result);
    $this->assertArrayHasKey('message', $result);
  }

  /**
   * Tests buildSectionFiles with empty inventory.
   *
   * @covers ::buildSectionFiles
   */
  public function testBuildSectionFilesEmpty(): void {
    $inventory = [
      'entity_types' => [],
      'totals' => [
        'entity_types' => 0,
        'bundles' => 0,
        'fields' => 0,
      ],
    ];

    $config = [
      'limits' => [
        'fields' => 30,
        'view_modes' => 5,
        'form_modes' => 2,
      ],
      'error_thresholds' => [
        'fields' => 36,
        'view_modes' => 6,
        'form_modes' => 2,
      ],
    ];

    $result = $this->invokeProtectedMethod('buildSectionFiles', [$inventory, $config]);

    $this->assertArrayHasKey('unused_fields', $result);
    $this->assertArrayHasKey('field_visibility', $result);
    $this->assertArrayHasKey('field_count', $result);
    $this->assertArrayHasKey('view_modes', $result);
    $this->assertArrayHasKey('form_modes', $result);
    $this->assertArrayHasKey('display_architecture', $result);
    $this->assertArrayHasKey('inventory', $result);
  }

  /**
   * Tests buildViewModesContent with no issues.
   *
   * @covers ::buildViewModesContent
   */
  public function testBuildViewModesContentNoIssues(): void {
    $this->componentBuilder->method('buildIssueListFromResults')
      ->willReturn(['#type' => 'issue_list']);

    $files = [
      'view_modes' => [
        'results' => [],
        'limits' => ['view_modes' => 5],
      ],
    ];

    $result = $this->invokeProtectedMethod('buildViewModesContent', [$files]);

    $this->assertNotEmpty($result);
  }

  /**
   * Tests collectDisplayArchitecture with empty inventory.
   *
   * @covers ::collectDisplayArchitecture
   */
  public function testCollectDisplayArchitectureEmpty(): void {
    $inventory = [
      'entity_types' => [],
      'totals' => [],
    ];

    $result = $this->invokeProtectedMethod('collectDisplayArchitecture', [$inventory]);

    $this->assertIsArray($result);
    $this->assertEmpty($result);
  }

  /**
   * Tests getActiveFormModes with no active modes.
   *
   * @covers ::getActiveFormModes
   * @covers ::loadFormDisplay
   */
  public function testGetActiveFormModesNoneActive(): void {
    $display_storage = $this->createMock(EntityStorageInterface::class);
    $display_storage->method('load')->willReturn(NULL);

    $this->entityTypeManager->method('getStorage')
      ->with('entity_form_display')
      ->willReturn($display_storage);

    $all_form_modes = ['default' => 'Default', 'custom' => 'Custom'];

    $result = $this->invokeProtectedMethod('getActiveFormModes', ['node', 'article', $all_form_modes]);

    // Should return default when no active modes found.
    $this->assertArrayHasKey('default', $result);
    $this->assertEquals('Default', $result['default']);
  }

  /**
   * Tests getActiveViewModes with no active modes.
   *
   * @covers ::getActiveViewModes
   * @covers ::loadViewDisplay
   */
  public function testGetActiveViewModesNoneActive(): void {
    $display_storage = $this->createMock(EntityStorageInterface::class);
    $display_storage->method('load')->willReturn(NULL);

    $this->entityTypeManager->method('getStorage')
      ->with('entity_view_display')
      ->willReturn($display_storage);

    $all_view_modes = ['default' => 'Default', 'teaser' => 'Teaser'];

    $result = $this->invokeProtectedMethod('getActiveViewModes', ['node', 'article', $all_view_modes]);

    // Should return default when no active modes found.
    $this->assertArrayHasKey('default', $result);
    $this->assertEquals('Default', $result['default']);
  }

  /**
   * Tests getBundleCustomFilters returns expected structure.
   *
   * @covers ::getBundleCustomFilters
   */
  public function testGetBundleCustomFilters(): void {
    $result = $this->invokeProtectedMethod('getBundleCustomFilters', []);

    $this->assertArrayHasKey('entity-type', $result);
    $this->assertArrayHasKey('bundle', $result);

    $this->assertEquals('Entity Type', $result['entity-type']['label']);
    $this->assertEquals('data-entity-type', $result['entity-type']['attribute']);
    $this->assertTrue($result['entity-type']['styled']);

    $this->assertEquals('Bundle', $result['bundle']['label']);
    $this->assertEquals('data-bundle', $result['bundle']['attribute']);
    $this->assertTrue($result['bundle']['styled']);
  }

  /**
   * Tests getContentEntityTypes filters by group.
   *
   * @covers ::getContentEntityTypes
   */
  public function testGetContentEntityTypes(): void {
    $content_type = $this->createMock(EntityTypeInterface::class);
    $content_type->method('getGroup')->willReturn('content');

    $config_type = $this->createMock(EntityTypeInterface::class);
    $config_type->method('getGroup')->willReturn('configuration');

    $this->entityTypeManager->method('getDefinitions')
      ->willReturn([
        'node' => $content_type,
        'user' => $content_type,
        'block' => $config_type,
      ]);

    $result = $this->invokeProtectedMethod('getContentEntityTypes', []);

    // Should only return content entity types.
    $this->assertArrayHasKey('node', $result);
    $this->assertArrayHasKey('user', $result);
    $this->assertArrayNotHasKey('block', $result);
  }

  /**
   * Tests getContentEntityTypes excludes certain types.
   *
   * @covers ::getContentEntityTypes
   */
  public function testGetContentEntityTypesExcludesCertainTypes(): void {
    $content_type = $this->createMock(EntityTypeInterface::class);
    $content_type->method('getGroup')->willReturn('content');

    $this->entityTypeManager->method('getDefinitions')
      ->willReturn([
        'node' => $content_type,
        'file' => $content_type,
        'shortcut' => $content_type,
      ]);

    $result = $this->invokeProtectedMethod('getContentEntityTypes', []);

    // Node should be included, file and shortcut are excluded.
    $this->assertArrayHasKey('node', $result);
    $this->assertArrayNotHasKey('file', $result);
    $this->assertArrayNotHasKey('shortcut', $result);
  }

  /**
   * Tests getFieldsCustomFilters returns expected structure.
   *
   * @covers ::getFieldsCustomFilters
   */
  public function testGetFieldsCustomFilters(): void {
    $result = $this->invokeProtectedMethod('getFieldsCustomFilters', []);

    $this->assertArrayHasKey('entity-type', $result);
    $this->assertArrayHasKey('bundle', $result);
    $this->assertArrayHasKey('field-type', $result);

    $this->assertEquals('Entity Type', $result['entity-type']['label']);
    $this->assertEquals('data-entity-type', $result['entity-type']['attribute']);

    $this->assertEquals('Bundle', $result['bundle']['label']);
    $this->assertEquals('data-bundle', $result['bundle']['attribute']);

    $this->assertEquals('Field Type', $result['field-type']['label']);
    $this->assertEquals('data-field-type', $result['field-type']['attribute']);
  }

  /**
   * Tests loadFormDisplay returns display when found.
   *
   * @covers ::loadFormDisplay
   */
  public function testLoadFormDisplayFound(): void {
    $display = $this->createMock(EntityFormDisplayInterface::class);

    $display_storage = $this->createMock(EntityStorageInterface::class);
    $display_storage->method('load')
      ->with('node.article.default')
      ->willReturn($display);

    $this->entityTypeManager->method('getStorage')
      ->with('entity_form_display')
      ->willReturn($display_storage);

    $result = $this->invokeProtectedMethod('loadFormDisplay', ['node', 'article', 'default']);

    $this->assertNotNull($result);
    $this->assertInstanceOf(EntityFormDisplayInterface::class, $result);
  }

  /**
   * Tests loadFormDisplay returns null when not found.
   *
   * @covers ::loadFormDisplay
   */
  public function testLoadFormDisplayNotFound(): void {
    $display_storage = $this->createMock(EntityStorageInterface::class);
    $display_storage->method('load')->willReturn(NULL);

    $this->entityTypeManager->method('getStorage')
      ->with('entity_form_display')
      ->willReturn($display_storage);

    $result = $this->invokeProtectedMethod('loadFormDisplay', ['node', 'article', 'nonexistent']);

    $this->assertNull($result);
  }

  /**
   * Tests loadViewDisplay returns display when found.
   *
   * @covers ::loadViewDisplay
   */
  public function testLoadViewDisplayFound(): void {
    $display = $this->createMock(EntityViewDisplayInterface::class);

    $display_storage = $this->createMock(EntityStorageInterface::class);
    $display_storage->method('load')
      ->with('node.article.default')
      ->willReturn($display);

    $this->entityTypeManager->method('getStorage')
      ->with('entity_view_display')
      ->willReturn($display_storage);

    $result = $this->invokeProtectedMethod('loadViewDisplay', ['node', 'article', 'default']);

    $this->assertNotNull($result);
    $this->assertInstanceOf(EntityViewDisplayInterface::class, $result);
  }

  /**
   * Tests loadViewDisplay returns null when not found.
   *
   * @covers ::loadViewDisplay
   */
  public function testLoadViewDisplayNotFound(): void {
    $display_storage = $this->createMock(EntityStorageInterface::class);
    $display_storage->method('load')->willReturn(NULL);

    $this->entityTypeManager->method('getStorage')
      ->with('entity_view_display')
      ->willReturn($display_storage);

    $result = $this->invokeProtectedMethod('loadViewDisplay', ['node', 'article', 'nonexistent']);

    $this->assertNull($result);
  }

  /**
   * Tests collectAllBundleIssues with field count over limit.
   *
   * Verifies that field count issues are collected when a bundle
   * exceeds the configured field limit.
   *
   * @covers ::buildSectionFiles
   */
  public function testCollectAllBundleIssuesFieldCount(): void {
    $inventory = [
      'entity_types' => [
        'node' => [
          'label' => 'Content',
          'bundles' => [
            'article' => [
              'label' => 'Article',
              'stats' => [
                'field_count' => 35,
                'hidden_in_all_view_modes' => 0,
                'hidden_in_all_form_modes' => 0,
              ],
              'fields' => [],
              'view_modes' => ['default' => 'Default'],
              'form_modes' => ['default' => 'Default'],
            ],
          ],
          'view_modes' => ['default' => 'Default'],
          'form_modes' => ['default' => 'Default'],
        ],
      ],
      'totals' => [
        'entity_types' => 1,
        'bundles' => 1,
        'fields' => 35,
      ],
    ];

    $config = [
      'limits' => [
        'fields' => 30,
        'view_modes' => 5,
        'form_modes' => 2,
      ],
      'error_thresholds' => [
        'fields' => 36,
        'view_modes' => 6,
        'form_modes' => 2,
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'buildSectionFiles',
      [$inventory, $config]
    );

    // field_count should have 1 warning result.
    $fieldCountResults = $result['field_count']['results'] ?? [];
    $this->assertCount(1, $fieldCountResults);
    $this->assertEquals('warning', $fieldCountResults[0]['severity']);
    $this->assertEquals(
      'FIELDS_OVER_LIMIT',
      $fieldCountResults[0]['code']
    );
  }

  /**
   * Tests collectAllBundleIssues with critical field count.
   *
   * Verifies that error severity is produced when field count exceeds
   * the error threshold.
   *
   * @covers ::buildSectionFiles
   */
  public function testCollectAllBundleIssuesCriticalFieldCount(): void {
    $inventory = [
      'entity_types' => [
        'node' => [
          'label' => 'Content',
          'bundles' => [
            'article' => [
              'label' => 'Article',
              'stats' => [
                'field_count' => 40,
                'hidden_in_all_view_modes' => 0,
                'hidden_in_all_form_modes' => 0,
              ],
              'fields' => [],
              'view_modes' => ['default' => 'Default'],
              'form_modes' => ['default' => 'Default'],
            ],
          ],
          'view_modes' => ['default' => 'Default'],
          'form_modes' => ['default' => 'Default'],
        ],
      ],
      'totals' => [
        'entity_types' => 1,
        'bundles' => 1,
        'fields' => 40,
      ],
    ];

    $config = [
      'limits' => [
        'fields' => 30,
        'view_modes' => 5,
        'form_modes' => 2,
      ],
      'error_thresholds' => [
        'fields' => 36,
        'view_modes' => 6,
        'form_modes' => 2,
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'buildSectionFiles',
      [$inventory, $config]
    );

    $fieldCountResults = $result['field_count']['results'] ?? [];
    $this->assertCount(1, $fieldCountResults);
    $this->assertEquals('error', $fieldCountResults[0]['severity']);
    $this->assertEquals(
      'FIELDS_CRITICAL',
      $fieldCountResults[0]['code']
    );
  }

  /**
   * Tests collectModeIssues with view modes over limit.
   *
   * Verifies that view mode issues are properly collected
   * as warnings when count exceeds limit.
   *
   * @covers ::buildSectionFiles
   */
  public function testCollectModeIssuesViewModesOverLimit(): void {
    $viewModes = [];
    for ($i = 0; $i < 7; $i++) {
      $viewModes["mode_$i"] = "Mode $i";
    }

    $inventory = [
      'entity_types' => [
        'node' => [
          'label' => 'Content',
          'bundles' => [
            'article' => [
              'label' => 'Article',
              'stats' => [
                'field_count' => 5,
                'hidden_in_all_view_modes' => 0,
                'hidden_in_all_form_modes' => 0,
              ],
              'fields' => [],
              'view_modes' => $viewModes,
              'form_modes' => ['default' => 'Default'],
            ],
          ],
          'view_modes' => $viewModes,
          'form_modes' => ['default' => 'Default'],
        ],
      ],
      'totals' => [
        'entity_types' => 1,
        'bundles' => 1,
        'fields' => 5,
      ],
    ];

    $config = [
      'limits' => [
        'fields' => 30,
        'view_modes' => 5,
        'form_modes' => 2,
      ],
      'error_thresholds' => [
        'fields' => 36,
        'view_modes' => 6,
        'form_modes' => 2,
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'buildSectionFiles',
      [$inventory, $config]
    );

    $viewModeResults = $result['view_modes']['results'] ?? [];
    $this->assertCount(1, $viewModeResults);
    $this->assertEquals('error', $viewModeResults[0]['severity']);
    $this->assertStringContainsString(
      'VIEW_MODES',
      $viewModeResults[0]['code']
    );
  }

  /**
   * Tests collectModeIssues with form modes over limit.
   *
   * Verifies that form mode issues are properly collected.
   *
   * @covers ::buildSectionFiles
   */
  public function testCollectModeIssuesFormModesOverLimit(): void {
    $formModes = [
      'default' => 'Default',
      'register' => 'Register',
      'edit' => 'Edit',
    ];

    $inventory = [
      'entity_types' => [
        'node' => [
          'label' => 'Content',
          'bundles' => [
            'article' => [
              'label' => 'Article',
              'stats' => [
                'field_count' => 5,
                'hidden_in_all_view_modes' => 0,
                'hidden_in_all_form_modes' => 0,
              ],
              'fields' => [],
              'view_modes' => ['default' => 'Default'],
              'form_modes' => $formModes,
            ],
          ],
          'view_modes' => ['default' => 'Default'],
          'form_modes' => $formModes,
        ],
      ],
      'totals' => [
        'entity_types' => 1,
        'bundles' => 1,
        'fields' => 5,
      ],
    ];

    $config = [
      'limits' => [
        'fields' => 30,
        'view_modes' => 5,
        'form_modes' => 2,
      ],
      'error_thresholds' => [
        'fields' => 36,
        'view_modes' => 6,
        'form_modes' => 3,
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'buildSectionFiles',
      [$inventory, $config]
    );

    $formModeResults = $result['form_modes']['results'] ?? [];
    $this->assertCount(1, $formModeResults);
    $this->assertStringContainsString(
      'FORM_MODES',
      $formModeResults[0]['code']
    );
  }

  /**
   * Tests collectFieldVisibilityIssues with unused fields.
   *
   * Verifies that fields hidden in both view and form modes
   * are reported as unused.
   *
   * @covers ::buildSectionFiles
   */
  public function testCollectFieldVisibilityIssuesUnused(): void {
    $this->setUpFieldsConfig();

    $display = $this->createMock(
      EntityViewDisplayInterface::class
    );
    $display->method('getComponents')->willReturn([]);
    $displayStorage = $this->createMock(
      EntityStorageInterface::class
    );
    $displayStorage->method('load')->willReturn($display);
    $this->entityTypeManager->method('getStorage')
      ->willReturn($displayStorage);

    $inventory = [
      'entity_types' => [
        'node' => [
          'label' => 'Content',
          'bundles' => [
            'article' => [
              'label' => 'Article',
              'stats' => [
                'field_count' => 1,
                'hidden_in_all_view_modes' => 1,
                'hidden_in_all_form_modes' => 1,
              ],
              'fields' => [
                'field_orphan' => [
                  'label' => 'Orphan Field',
                  'type' => 'text',
                  'hidden_in_all_view_modes' => TRUE,
                  'hidden_in_all_form_modes' => TRUE,
                ],
              ],
              'view_modes' => ['default' => 'Default'],
              'form_modes' => ['default' => 'Default'],
            ],
          ],
          'view_modes' => ['default' => 'Default'],
          'form_modes' => ['default' => 'Default'],
        ],
      ],
      'totals' => [
        'entity_types' => 1,
        'bundles' => 1,
        'fields' => 1,
      ],
    ];

    $config = [
      'limits' => [
        'fields' => 30,
        'view_modes' => 5,
        'form_modes' => 2,
      ],
      'error_thresholds' => [
        'fields' => 36,
        'view_modes' => 6,
        'form_modes' => 2,
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'buildSectionFiles',
      [$inventory, $config]
    );

    $unusedResults = $result['unused_fields']['results'] ?? [];
    $this->assertCount(1, $unusedResults);
    $this->assertEquals('FIELD_UNUSED', $unusedResults[0]['code']);
    $this->assertEquals('warning', $unusedResults[0]['severity']);
    $this->assertEquals(1, $result['unused_fields']['count']);
  }

  /**
   * Tests collectFieldVisibilityIssues with not-displayed field.
   *
   * Verifies that fields hidden only in view modes are
   * reported as "not displayed".
   *
   * @covers ::buildSectionFiles
   */
  public function testCollectFieldVisibilityIssuesNotDisplayed(): void {
    $this->setUpFieldsConfig();

    $display = $this->createMock(
      EntityViewDisplayInterface::class
    );
    $display->method('getComponents')->willReturn([]);
    $displayStorage = $this->createMock(
      EntityStorageInterface::class
    );
    $displayStorage->method('load')->willReturn($display);
    $this->entityTypeManager->method('getStorage')
      ->willReturn($displayStorage);

    $inventory = [
      'entity_types' => [
        'node' => [
          'label' => 'Content',
          'bundles' => [
            'article' => [
              'label' => 'Article',
              'stats' => [
                'field_count' => 1,
                'hidden_in_all_view_modes' => 1,
                'hidden_in_all_form_modes' => 0,
              ],
              'fields' => [
                'field_form_only' => [
                  'label' => 'Form Only',
                  'type' => 'string',
                  'hidden_in_all_view_modes' => TRUE,
                  'hidden_in_all_form_modes' => FALSE,
                ],
              ],
              'view_modes' => ['default' => 'Default'],
              'form_modes' => ['default' => 'Default'],
            ],
          ],
          'view_modes' => ['default' => 'Default'],
          'form_modes' => ['default' => 'Default'],
        ],
      ],
      'totals' => [
        'entity_types' => 1,
        'bundles' => 1,
        'fields' => 1,
      ],
    ];

    $config = [
      'limits' => [
        'fields' => 30,
        'view_modes' => 5,
        'form_modes' => 2,
      ],
      'error_thresholds' => [
        'fields' => 36,
        'view_modes' => 6,
        'form_modes' => 2,
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'buildSectionFiles',
      [$inventory, $config]
    );

    $visibilityResults = $result['field_visibility']['results'] ?? [];
    $this->assertCount(1, $visibilityResults);
    $this->assertEquals(
      'FIELD_NOT_DISPLAYED',
      $visibilityResults[0]['code']
    );
    $this->assertEquals('notice', $visibilityResults[0]['severity']);
    $details = $visibilityResults[0]['details'];
    $this->assertEquals('not_displayed', $details['issue_type']);
  }

  /**
   * Tests collectFieldVisibilityIssues with not-in-form field.
   *
   * Verifies that fields hidden only in form modes are
   * reported as "not in form".
   *
   * @covers ::buildSectionFiles
   */
  public function testCollectFieldVisibilityIssuesNotInForm(): void {
    $this->setUpFieldsConfig();

    $display = $this->createMock(
      EntityViewDisplayInterface::class
    );
    $display->method('getComponents')->willReturn([]);
    $displayStorage = $this->createMock(
      EntityStorageInterface::class
    );
    $displayStorage->method('load')->willReturn($display);
    $this->entityTypeManager->method('getStorage')
      ->willReturn($displayStorage);

    $inventory = [
      'entity_types' => [
        'node' => [
          'label' => 'Content',
          'bundles' => [
            'article' => [
              'label' => 'Article',
              'stats' => [
                'field_count' => 1,
                'hidden_in_all_view_modes' => 0,
                'hidden_in_all_form_modes' => 1,
              ],
              'fields' => [
                'field_display_only' => [
                  'label' => 'Display Only',
                  'type' => 'string',
                  'hidden_in_all_view_modes' => FALSE,
                  'hidden_in_all_form_modes' => TRUE,
                ],
              ],
              'view_modes' => ['default' => 'Default'],
              'form_modes' => ['default' => 'Default'],
            ],
          ],
          'view_modes' => ['default' => 'Default'],
          'form_modes' => ['default' => 'Default'],
        ],
      ],
      'totals' => [
        'entity_types' => 1,
        'bundles' => 1,
        'fields' => 1,
      ],
    ];

    $config = [
      'limits' => [
        'fields' => 30,
        'view_modes' => 5,
        'form_modes' => 2,
      ],
      'error_thresholds' => [
        'fields' => 36,
        'view_modes' => 6,
        'form_modes' => 2,
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'buildSectionFiles',
      [$inventory, $config]
    );

    $visibilityResults = $result['field_visibility']['results'] ?? [];
    $this->assertCount(1, $visibilityResults);
    $this->assertEquals(
      'FIELD_NOT_IN_FORM',
      $visibilityResults[0]['code']
    );
    $details = $visibilityResults[0]['details'];
    $this->assertEquals('not_in_form', $details['issue_type']);
  }

  /**
   * Tests assembleResultFiles produces correct structure.
   *
   * Verifies that result files contain the expected keys
   * including limits, error_thresholds and architecture.
   *
   * @covers ::buildSectionFiles
   */
  public function testAssembleResultFilesStructure(): void {
    $inventory = [
      'entity_types' => [],
      'totals' => [
        'entity_types' => 0,
        'bundles' => 0,
        'fields' => 0,
      ],
    ];

    $config = [
      'limits' => [
        'fields' => 30,
        'view_modes' => 5,
        'form_modes' => 2,
      ],
      'error_thresholds' => [
        'fields' => 36,
        'view_modes' => 6,
        'form_modes' => 2,
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'buildSectionFiles',
      [$inventory, $config]
    );

    // Unused fields should have count key.
    $this->assertArrayHasKey('count', $result['unused_fields']);
    $this->assertEquals(0, $result['unused_fields']['count']);

    // Field visibility should have count key.
    $this->assertArrayHasKey('count', $result['field_visibility']);
    $this->assertEquals(0, $result['field_visibility']['count']);

    // Threshold files should have limits and error_thresholds.
    $this->assertArrayHasKey('limits', $result['field_count']);
    $this->assertArrayHasKey(
      'error_thresholds',
      $result['field_count']
    );
    $this->assertArrayHasKey('limits', $result['view_modes']);
    $this->assertArrayHasKey('limits', $result['form_modes']);

    // Display architecture should have architecture key.
    $this->assertArrayHasKey(
      'architecture',
      $result['display_architecture']
    );

    // Inventory should have entity_types and totals.
    $this->assertArrayHasKey(
      'entity_types',
      $result['inventory']
    );
    $this->assertArrayHasKey('totals', $result['inventory']);
  }

  /**
   * Tests buildThresholdResultFile with mixed issues.
   *
   * Verifies that errors and warnings are counted correctly
   * from the issues array.
   *
   * @covers ::buildSectionFiles
   */
  public function testBuildThresholdResultFileMixedIssues(): void {
    $inventory = [
      'entity_types' => [
        'node' => [
          'label' => 'Content',
          'bundles' => [
            'article' => [
              'label' => 'Article',
              'stats' => [
                'field_count' => 35,
                'hidden_in_all_view_modes' => 0,
                'hidden_in_all_form_modes' => 0,
              ],
              'fields' => [],
              'view_modes' => ['default' => 'Default'],
              'form_modes' => ['default' => 'Default'],
            ],
            'page' => [
              'label' => 'Page',
              'stats' => [
                'field_count' => 40,
                'hidden_in_all_view_modes' => 0,
                'hidden_in_all_form_modes' => 0,
              ],
              'fields' => [],
              'view_modes' => ['default' => 'Default'],
              'form_modes' => ['default' => 'Default'],
            ],
          ],
          'view_modes' => ['default' => 'Default'],
          'form_modes' => ['default' => 'Default'],
        ],
      ],
      'totals' => [
        'entity_types' => 1,
        'bundles' => 2,
        'fields' => 75,
      ],
    ];

    $config = [
      'limits' => [
        'fields' => 30,
        'view_modes' => 5,
        'form_modes' => 2,
      ],
      'error_thresholds' => [
        'fields' => 36,
        'view_modes' => 6,
        'form_modes' => 2,
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'buildSectionFiles',
      [$inventory, $config]
    );

    $fieldCountResults = $result['field_count']['results'] ?? [];
    $this->assertCount(2, $fieldCountResults);

    // Article (35 fields): warning.
    // Page (40 fields): error.
    $severities = array_column($fieldCountResults, 'severity');
    $this->assertContains('warning', $severities);
    $this->assertContains('error', $severities);

    // Summary should tally errors and warnings.
    $this->assertEquals(
      1,
      $result['field_count']['summary']['errors']
    );
    $this->assertEquals(
      1,
      $result['field_count']['summary']['warnings']
    );
  }

  /**
   * Tests buildCheckContent for view_modes with issues.
   *
   * Verifies that the view modes content section builds correctly
   * with the threshold issue pattern.
   *
   * @covers ::buildCheckContent
   * @covers ::buildViewModesContent
   */
  public function testBuildCheckContentViewModesWithIssues(): void {
    $this->componentBuilder->method('buildIssueListFromResults')
      ->willReturnCallback(function ($results, $message, $callback) {
        $item = $callback([
          'severity' => 'warning',
          'code' => 'VIEW_MODES_OVER_LIMIT',
          'message' => 'Too many view modes',
          'details' => [
            'entity_type' => 'node',
            'entity_type_label' => 'Content',
            'bundle' => 'article',
            'bundle_label' => 'Article',
            'view_mode_count' => 8,
            'limit' => 5,
            'error_threshold' => 6,
            'view_modes' => ['default', 'teaser', 'full'],
            'severity_level' => 'warning',
          ],
        ], $this->componentBuilder);
        return ['#type' => 'issue_list', 'test_item' => $item];
      });

    $data = [
      '_files' => [
        'view_modes' => [
          'results' => [
            [
              'severity' => 'warning',
              'code' => 'VIEW_MODES_OVER_LIMIT',
              'message' => 'Too many view modes',
              'details' => [
                'entity_type' => 'node',
                'entity_type_label' => 'Content',
                'bundle' => 'article',
                'bundle_label' => 'Article',
                'view_mode_count' => 8,
                'limit' => 5,
                'error_threshold' => 6,
                'view_modes' => ['default', 'teaser', 'full'],
                'severity_level' => 'warning',
              ],
            ],
          ],
          'limits' => ['view_modes' => 5],
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent(
      'view_modes',
      $data
    );
    $this->assertNotEmpty($result);
    $this->assertArrayHasKey('test_item', $result);
    // Verify the issue item has expected structure.
    $item = $result['test_item'];
    $this->assertEquals('VIEW_MODES', $item['code']);
    $this->assertArrayHasKey('description', $item);
    $this->assertArrayHasKey('custom_data', $item);
    $this->assertEquals('node', $item['custom_data']['entity-type']);
  }

  /**
   * Tests buildCheckContent for form_modes with critical issues.
   *
   * Verifies that error severity produces "Critical" label.
   *
   * @covers ::buildCheckContent
   * @covers ::buildFormModesContent
   */
  public function testBuildCheckContentFormModesCritical(): void {
    $this->componentBuilder->method('buildIssueListFromResults')
      ->willReturnCallback(function ($results, $message, $callback) {
        $item = $callback([
          'severity' => 'error',
          'code' => 'FORM_MODES_CRITICAL',
          'message' => 'Critical form modes',
          'details' => [
            'entity_type' => 'node',
            'entity_type_label' => 'Content',
            'bundle' => 'article',
            'bundle_label' => 'Article',
            'form_mode_count' => 5,
            'limit' => 2,
            'error_threshold' => 3,
            'form_modes' => ['default', 'register', 'edit'],
            'severity_level' => 'error',
          ],
        ], $this->componentBuilder);
        return ['#type' => 'issue_list', 'test_item' => $item];
      });

    $data = [
      '_files' => [
        'form_modes' => [
          'results' => [
            [
              'severity' => 'error',
              'code' => 'FORM_MODES_CRITICAL',
              'message' => 'Critical form modes',
              'details' => [
                'entity_type' => 'node',
                'entity_type_label' => 'Content',
                'bundle' => 'article',
                'bundle_label' => 'Article',
                'form_mode_count' => 5,
                'limit' => 2,
                'error_threshold' => 3,
                'form_modes' => ['default', 'register', 'edit'],
                'severity_level' => 'error',
              ],
            ],
          ],
          'limits' => ['form_modes' => 2],
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent('form_modes', $data);
    $this->assertNotEmpty($result);
    $item = $result['test_item'];
    $this->assertEquals('FORM_MODES', $item['code']);
    $this->assertEquals('Critical', $item['label']);
  }

  /**
   * Tests buildCheckContent for field_visibility with not_in_form.
   *
   * Verifies correct label for "not in form" issue type.
   *
   * @covers ::buildCheckContent
   * @covers ::buildFieldVisibilityContent
   * @covers ::buildVisibilityIssueItem
   */
  public function testBuildCheckContentVisibilityNotInForm(): void {
    $this->componentBuilder->method('buildIssueListFromResults')
      ->willReturnCallback(function ($results, $message, $callback) {
        $item = $callback([
          'severity' => 'notice',
          'code' => 'FIELD_NOT_IN_FORM',
          'message' => 'Field not in form',
          'details' => [
            'field_name' => 'field_computed',
            'field_label' => 'Computed',
            'field_type' => 'integer',
            'entity_type' => 'node',
            'entity_type_label' => 'Content',
            'bundle' => 'article',
            'bundle_label' => 'Article',
            'issue_type' => 'not_in_form',
          ],
        ], $this->componentBuilder);
        return ['#type' => 'issue_list', 'test_item' => $item];
      });

    $data = [
      '_files' => [
        'field_visibility' => [
          'results' => [
            [
              'severity' => 'notice',
              'code' => 'FIELD_NOT_IN_FORM',
              'message' => 'Field not in form',
              'details' => [
                'field_name' => 'field_computed',
                'field_label' => 'Computed',
                'field_type' => 'integer',
                'entity_type' => 'node',
                'entity_type_label' => 'Content',
                'bundle' => 'article',
                'bundle_label' => 'Article',
                'issue_type' => 'not_in_form',
              ],
            ],
          ],
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent(
      'field_visibility',
      $data
    );
    $this->assertNotEmpty($result);
    $item = $result['test_item'];
    $this->assertEquals('VISIBILITY', $item['code']);
    $this->assertEquals('Not in form', $item['label']);
    $this->assertEquals(
      'integer',
      $item['custom_data']['field-type']
    );
  }

  /**
   * Tests buildDisplayArchitectureContent with data.
   *
   * Verifies that architecture sections are built for each
   * entity type/bundle combination.
   *
   * @covers ::buildDisplayArchitectureContent
   */
  public function testBuildDisplayArchitectureContentWithData(): void {
    $this->componentBuilder->method('section')
      ->willReturn([
        '#type' => 'details',
        '#title' => 'Section',
      ]);

    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);
    $this->componentBuilder->method('header')
      ->willReturn(['data' => 'Header']);
    $this->componentBuilder->method('cell')
      ->willReturn(['data' => 'Cell']);
    $this->componentBuilder->method('row')
      ->willReturn(['data' => ['Cell']]);

    $files = [
      'display_architecture' => [
        'architecture' => [
          'node' => [
            'article' => [
              'label' => 'Article',
              'view_displays' => [
                'default' => [
                  'field_body' => [
                    'formatter' => 'text_default',
                    'weight' => 0,
                    'label' => 'hidden',
                  ],
                ],
                'teaser' => [
                  'field_body' => [
                    'formatter' => 'text_summary',
                    'weight' => 0,
                    'label' => 'hidden',
                  ],
                ],
              ],
            ],
          ],
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'buildDisplayArchitectureContent',
      [$files]
    );

    $this->assertArrayHasKey('#type', $result);
    $this->assertEquals('container', $result['#type']);
    $this->assertArrayHasKey('info', $result);
    // Should have a section for node:article.
    $this->assertArrayHasKey('arch_node_article', $result);
  }

  /**
   * Tests buildBundleArchitectureSection with empty view displays.
   *
   * Verifies that an empty array is returned when view_displays
   * is empty.
   *
   * @covers ::buildDisplayArchitectureContent
   */
  public function testBuildArchitectureSectionEmptyDisplays(): void {
    $this->componentBuilder->method('section')
      ->willReturn(['#type' => 'details']);
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);
    $this->componentBuilder->method('header')
      ->willReturn(['data' => 'Header']);

    $files = [
      'display_architecture' => [
        'architecture' => [
          'node' => [
            'article' => [
              'label' => 'Article',
              'view_displays' => [],
            ],
          ],
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'buildDisplayArchitectureContent',
      [$files]
    );

    // Empty displays should not create section.
    $this->assertArrayNotHasKey('arch_node_article', $result);
  }

  /**
   * Tests buildInventoryContent with entity type data.
   *
   * Verifies that inventory content includes overview table
   * and bundle details.
   *
   * @covers ::buildInventoryContent
   */
  public function testBuildInventoryContentWithData(): void {
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);
    $this->componentBuilder->method('header')
      ->willReturn(['data' => 'Header']);
    $this->componentBuilder->method('cell')
      ->willReturn(['data' => 'Cell']);
    $this->componentBuilder->method('row')
      ->willReturn(['data' => ['Cell']]);
    $this->componentBuilder->method('itemName')
      ->willReturn('Content (node)');
    $this->componentBuilder->method('section')
      ->willReturn(['#type' => 'details']);

    $files = [
      'inventory' => [
        'entity_types' => [
          'node' => [
            'label' => 'Content',
            'bundles' => [
              'article' => [
                'label' => 'Article',
                'stats' => ['field_count' => 10],
                'view_modes' => ['default' => 'Default'],
                'form_modes' => ['default' => 'Default'],
              ],
              'page' => [
                'label' => 'Page',
                'stats' => ['field_count' => 5],
                'view_modes' => ['default' => 'Default'],
                'form_modes' => ['default' => 'Default'],
              ],
            ],
            'view_modes' => [
              'default' => 'Default',
              'teaser' => 'Teaser',
            ],
          ],
        ],
        'totals' => [
          'entity_types' => 1,
          'bundles' => 2,
          'fields' => 15,
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'buildInventoryContent',
      [$files]
    );

    $this->assertArrayHasKey('#type', $result);
    $this->assertEquals('container', $result['#type']);
    $this->assertArrayHasKey('summary', $result);
    $this->assertArrayHasKey('table', $result);
    // Should have bundle detail since there are 2 bundles.
    $this->assertArrayHasKey('bundle_detail_node', $result);
  }

  /**
   * Tests buildInventoryContent with single bundle.
   *
   * Verifies that bundle detail sections are not created when
   * there is only one bundle.
   *
   * @covers ::buildInventoryContent
   */
  public function testBuildInventoryContentSingleBundle(): void {
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);
    $this->componentBuilder->method('header')
      ->willReturn(['data' => 'Header']);
    $this->componentBuilder->method('cell')
      ->willReturn(['data' => 'Cell']);
    $this->componentBuilder->method('row')
      ->willReturn(['data' => ['Cell']]);
    $this->componentBuilder->method('itemName')
      ->willReturn('Content (node)');

    $files = [
      'inventory' => [
        'entity_types' => [
          'node' => [
            'label' => 'Content',
            'bundles' => [
              'article' => [
                'label' => 'Article',
                'stats' => ['field_count' => 10],
                'view_modes' => ['default' => 'Default'],
                'form_modes' => ['default' => 'Default'],
              ],
            ],
            'view_modes' => ['default' => 'Default'],
          ],
        ],
        'totals' => [
          'entity_types' => 1,
          'bundles' => 1,
          'fields' => 10,
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'buildInventoryContent',
      [$files]
    );

    $this->assertArrayHasKey('#type', $result);
    // Should NOT have bundle detail for single bundle.
    $this->assertArrayNotHasKey('bundle_detail_node', $result);
  }

  /**
   * Tests collectDisplayArchitecture with bundle data.
   *
   * Verifies that display architecture collects field formatter
   * information from view display entities.
   *
   * @covers ::collectDisplayArchitecture
   */
  public function testCollectDisplayArchitectureWithData(): void {
    $display = $this->createMock(EntityViewDisplayInterface::class);
    $display->method('getComponents')
      ->willReturn([
        'field_body' => [
          'type' => 'text_default',
          'weight' => 0,
          'label' => 'above',
        ],
      ]);

    $display_storage = $this->createMock(EntityStorageInterface::class);
    $display_storage->method('load')
      ->willReturn($display);

    $this->entityTypeManager->method('getStorage')
      ->with('entity_view_display')
      ->willReturn($display_storage);

    $inventory = [
      'entity_types' => [
        'node' => [
          'bundles' => [
            'article' => [
              'label' => 'Article',
              'view_modes' => ['default' => 'Default'],
              'fields' => [
                'field_body' => [
                  'label' => 'Body',
                  'type' => 'text',
                ],
              ],
            ],
          ],
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'collectDisplayArchitecture',
      [$inventory]
    );

    $this->assertArrayHasKey('node', $result);
    $this->assertArrayHasKey('article', $result['node']);
    $this->assertArrayHasKey(
      'view_displays',
      $result['node']['article']
    );
    $this->assertArrayHasKey(
      'default',
      $result['node']['article']['view_displays']
    );
    $fieldData = $result['node']['article']['view_displays']['default']['field_body'];
    $this->assertEquals('text_default', $fieldData['formatter']);
  }

  /**
   * Tests collectDisplayArchitecture with hidden field.
   *
   * Verifies that fields not in the display components
   * are marked as hidden.
   *
   * @covers ::collectDisplayArchitecture
   */
  public function testCollectDisplayArchitectureHiddenField(): void {
    $display = $this->createMock(EntityViewDisplayInterface::class);
    $display->method('getComponents')
      ->willReturn([]);

    $display_storage = $this->createMock(EntityStorageInterface::class);
    $display_storage->method('load')
      ->willReturn($display);

    $this->entityTypeManager->method('getStorage')
      ->with('entity_view_display')
      ->willReturn($display_storage);

    $inventory = [
      'entity_types' => [
        'node' => [
          'bundles' => [
            'article' => [
              'label' => 'Article',
              'view_modes' => ['default' => 'Default'],
              'fields' => [
                'field_hidden' => [
                  'label' => 'Hidden',
                  'type' => 'text',
                ],
              ],
            ],
          ],
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'collectDisplayArchitecture',
      [$inventory]
    );

    $fieldData = $result['node']['article']['view_displays']['default']['field_hidden'];
    $this->assertEquals('hidden', $fieldData['formatter']);
    $this->assertNull($fieldData['weight']);
  }

  /**
   * Tests collectDisplayArchitecture with empty fields.
   *
   * Verifies that bundles with no fields produce no architecture.
   *
   * @covers ::collectDisplayArchitecture
   */
  public function testCollectDisplayArchitectureNoFields(): void {
    $inventory = [
      'entity_types' => [
        'node' => [
          'bundles' => [
            'article' => [
              'label' => 'Article',
              'view_modes' => ['default' => 'Default'],
              'fields' => [],
            ],
          ],
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'collectDisplayArchitecture',
      [$inventory]
    );

    $this->assertEmpty($result);
  }

  /**
   * Tests analyzeFieldDisplayVisibility through analyzeBundleFields.
   *
   * Verifies that field visibility is correctly analyzed through
   * the public-facing analyzeBundleFields method.
   *
   * @covers ::analyzeBundleFields
   */
  public function testAnalyzeFieldDisplayVisibilityVisible(): void {
    $field = $this->createMockFieldDefinition(
      'field_body',
      'Body',
      'text_long'
    );

    $this->entityFieldManager->method('getFieldDefinitions')
      ->with('node', 'article')
      ->willReturn(['field_body' => $field]);

    $viewDisplay = $this->createMock(
      EntityViewDisplayInterface::class
    );
    $viewDisplay->method('getComponent')
      ->with('field_body')
      ->willReturn([
        'type' => 'text_default',
        'weight' => 0,
      ]);

    $formDisplay = $this->createMock(
      EntityFormDisplayInterface::class
    );
    $formDisplay->method('getComponent')
      ->with('field_body')
      ->willReturn([
        'type' => 'text_textarea',
        'weight' => 0,
      ]);

    $viewStorage = $this->createMock(EntityStorageInterface::class);
    $viewStorage->method('load')
      ->willReturn($viewDisplay);

    $formStorage = $this->createMock(EntityStorageInterface::class);
    $formStorage->method('load')
      ->willReturn($formDisplay);

    $this->entityTypeManager->method('getStorage')
      ->willReturnCallback(
        function ($type) use ($viewStorage, $formStorage) {
          return $type === 'entity_view_display'
            ? $viewStorage
            : $formStorage;
        }
      );

    $result = $this->invokeProtectedMethod('analyzeBundleFields', [
      'node',
      'article',
      ['label' => 'Article'],
      ['default' => 'Default'],
      ['default' => 'Default'],
    ]);

    $this->assertArrayHasKey('field_body', $result['fields']);
    $fieldInfo = $result['fields']['field_body'];
    $this->assertFalse($fieldInfo['hidden_in_all_view_modes']);
    $this->assertFalse($fieldInfo['hidden_in_all_form_modes']);
    $this->assertEquals('Body', $fieldInfo['label']);
    $this->assertEquals('text_long', $fieldInfo['type']);
  }

  /**
   * Tests analyzeFieldDisplayVisibility with hidden field.
   *
   * Verifies that fields not found in displays are marked hidden.
   *
   * @covers ::analyzeBundleFields
   */
  public function testAnalyzeFieldDisplayVisibilityHidden(): void {
    $field = $this->createMockFieldDefinition(
      'field_hidden',
      'Hidden',
      'string'
    );

    $this->entityFieldManager->method('getFieldDefinitions')
      ->with('node', 'article')
      ->willReturn(['field_hidden' => $field]);

    $viewDisplay = $this->createMock(
      EntityViewDisplayInterface::class
    );
    $viewDisplay->method('getComponent')
      ->with('field_hidden')
      ->willReturn(NULL);

    $formDisplay = $this->createMock(
      EntityFormDisplayInterface::class
    );
    $formDisplay->method('getComponent')
      ->with('field_hidden')
      ->willReturn(NULL);

    $viewStorage = $this->createMock(EntityStorageInterface::class);
    $viewStorage->method('load')
      ->willReturn($viewDisplay);

    $formStorage = $this->createMock(EntityStorageInterface::class);
    $formStorage->method('load')
      ->willReturn($formDisplay);

    $this->entityTypeManager->method('getStorage')
      ->willReturnCallback(
        function ($type) use ($viewStorage, $formStorage) {
          return $type === 'entity_view_display'
            ? $viewStorage
            : $formStorage;
        }
      );

    $result = $this->invokeProtectedMethod('analyzeBundleFields', [
      'node',
      'article',
      ['label' => 'Article'],
      ['default' => 'Default'],
      ['default' => 'Default'],
    ]);

    $this->assertArrayHasKey('field_hidden', $result['fields']);
    $fieldInfo = $result['fields']['field_hidden'];
    $this->assertTrue($fieldInfo['hidden_in_all_view_modes']);
    $this->assertTrue($fieldInfo['hidden_in_all_form_modes']);
    $this->assertEquals(1, $result['stats']['hidden_in_all_view_modes']);
    $this->assertEquals(1, $result['stats']['hidden_in_all_form_modes']);
  }

  /**
   * Tests accumulateFieldVisibilityStats through calculateStats.
   *
   * Verifies that field visibility statistics are correctly
   * accumulated across bundles.
   *
   * @covers ::calculateStats
   */
  public function testAccumulateFieldVisibilityStats(): void {
    $this->setUpFieldsConfig();

    $inventory = [
      'entity_types' => [
        'node' => [
          'bundles' => [
            'article' => [
              'stats' => [
                'field_count' => 5,
                'hidden_in_all_view_modes' => 0,
                'hidden_in_all_form_modes' => 0,
              ],
              'fields' => [
                'field_unused' => [
                  'hidden_in_all_view_modes' => TRUE,
                  'hidden_in_all_form_modes' => TRUE,
                ],
                'field_not_displayed' => [
                  'hidden_in_all_view_modes' => TRUE,
                  'hidden_in_all_form_modes' => FALSE,
                ],
                'field_not_in_form' => [
                  'hidden_in_all_view_modes' => FALSE,
                  'hidden_in_all_form_modes' => TRUE,
                ],
                'field_visible' => [
                  'hidden_in_all_view_modes' => FALSE,
                  'hidden_in_all_form_modes' => FALSE,
                ],
              ],
              'view_modes' => ['default' => 'Default'],
              'form_modes' => ['default' => 'Default'],
            ],
          ],
        ],
      ],
      'totals' => [
        'entity_types' => 1,
        'bundles' => 1,
        'fields' => 5,
      ],
    ];

    $config = [
      'limits' => [
        'fields' => 30,
        'view_modes' => 5,
        'form_modes' => 2,
      ],
      'error_thresholds' => [
        'fields' => 36,
        'view_modes' => 6,
        'form_modes' => 2,
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'calculateStats',
      [$inventory, $config]
    );

    $this->assertEquals(1, $result['fields_unused']);
    $this->assertEquals(1, $result['fields_not_displayed']);
    $this->assertEquals(1, $result['fields_not_in_form']);
  }

  /**
   * Tests that the fields allowed to be hidden match by type, bundle and field.
   *
   * @covers ::isFieldAllowedHidden
   * @dataProvider providerFieldsAllowedHidden
   */
  #[DataProvider('providerFieldsAllowedHidden')]
  public function testIsFieldAllowedHidden(string $entityType, string $bundle, string $field, bool $expected): void {
    $this->setUpFieldsConfig(['ignored_fields' => "node:article:field_color\nparagraph:*:field_anchor"]);

    $this->assertSame($expected, $this->invokeProtectedMethod('isFieldAllowedHidden', [$entityType, $bundle, $field]));
  }

  /**
   * Data provider for testIsFieldAllowedHidden().
   *
   * @return array<string, array{string, string, string, bool}>
   *   Entity type, bundle, field name and the expected result.
   */
  public static function providerFieldsAllowedHidden(): array {
    return [
      'exact match' => ['node', 'article', 'field_color', TRUE],
      'bundle wildcard' => ['paragraph', 'hero', 'field_anchor', TRUE],
      'other bundle without wildcard' => ['node', 'page', 'field_color', FALSE],
      'other field' => ['node', 'article', 'field_other', FALSE],
      'other entity type' => ['paragraph', 'hero', 'field_color', FALSE],
    ];
  }

  /**
   * Tests that fields allowed to be hidden are acknowledged and not scored.
   *
   * @covers ::isFieldAllowedHidden
   * @covers ::collectFieldVisibilityIssues
   * @covers ::assembleResultFiles
   * @covers ::accumulateFieldVisibilityStats
   */
  public function testFieldsAllowedHiddenAreAcknowledgedAndNotScored(): void {
    $this->setUpFieldsConfig(['ignored_fields' => "node:article:field_unused\nnode:*:field_no_view\nnode:article:field_no_form"]);
    $display = $this->createMock(EntityViewDisplayInterface::class);
    $display->method('getComponents')->willReturn([]);
    $displayStorage = $this->createMock(EntityStorageInterface::class);
    $displayStorage->method('load')->willReturn($display);
    $this->entityTypeManager->method('getStorage')->willReturn($displayStorage);

    $hidden = fn(string $label, bool $view, bool $form): array => [
      'label' => $label,
      'type' => 'text',
      'hidden_in_all_view_modes' => $view,
      'hidden_in_all_form_modes' => $form,
    ];
    $inventory = [
      'entity_types' => [
        'node' => [
          'label' => 'Content',
          'bundles' => [
            'article' => [
              'label' => 'Article',
              'stats' => [
                'field_count' => 6,
                'hidden_in_all_view_modes' => 4,
                'hidden_in_all_form_modes' => 3,
              ],
              'fields' => [
                'field_unused' => $hidden('Allowed unused', TRUE, TRUE),
                'field_no_view' => $hidden('Allowed no view', TRUE, FALSE),
                'field_no_form' => $hidden('Allowed no form', FALSE, TRUE),
                'field_reported_unused' => $hidden('Reported unused', TRUE, TRUE),
                'field_reported_no_view' => $hidden('Reported no view', TRUE, FALSE),
                'field_visible' => $hidden('Visible', FALSE, FALSE),
              ],
              'view_modes' => ['default' => 'Default'],
              'form_modes' => ['default' => 'Default'],
            ],
          ],
          'view_modes' => ['default' => 'Default'],
          'form_modes' => ['default' => 'Default'],
        ],
      ],
      'totals' => [
        'entity_types' => 1,
        'bundles' => 1,
        'fields' => 6,
      ],
    ];
    $config = [
      'limits' => ['fields' => 30, 'view_modes' => 5, 'form_modes' => 2],
      'error_thresholds' => ['fields' => 36, 'view_modes' => 6, 'form_modes' => 2],
    ];

    $files = $this->invokeProtectedMethod('buildSectionFiles', [$inventory, $config]);
    $stats = $this->invokeProtectedMethod('calculateStats', [$inventory, $config]);

    $unused = [];
    foreach ($files['unused_fields']['results'] as $item) {
      $unused[$item['details']['field_name']] = $item['severity'];
    }
    $this->assertSame(['field_unused' => 'info', 'field_reported_unused' => 'warning'], $unused);
    $visibility = [];
    foreach ($files['field_visibility']['results'] as $item) {
      $visibility[$item['details']['field_name']] = $item['severity'];
    }
    $this->assertSame([
      'field_no_view' => 'info',
      'field_no_form' => 'info',
      'field_reported_no_view' => 'notice',
    ], $visibility);
    $acknowledged = $files['unused_fields']['results'][0];
    $this->assertTrue($acknowledged['details']['acknowledged']);
    $this->assertSame('allowed to be hidden in the Fields audit settings', $acknowledged['details']['acknowledged_reason']);

    // Only the reported fields are counted.
    $this->assertSame(1, $files['unused_fields']['summary']['warnings']);
    $this->assertSame(1, $files['unused_fields']['count']);
    $this->assertSame(1, $files['field_visibility']['summary']['notices']);
    $this->assertSame(1, $files['field_visibility']['count']);
    $this->assertSame(1, $stats['fields_unused']);
    $this->assertSame(1, $stats['fields_not_displayed']);
    $this->assertSame(0, $stats['fields_not_in_form']);
  }

  /**
   * Tests calculateScores with visibility issues.
   *
   * Verifies that field_visibility score is penalized
   * for partially visible fields.
   *
   * @covers ::calculateScores
   */
  public function testCalculateScoresWithVisibilityIssues(): void {
    $this->setUpFieldsConfig();

    $inventory = [
      'entity_types' => [
        'node' => [
          'bundles' => [
            'article' => [
              'stats' => [
                'field_count' => 10,
                'hidden_in_all_view_modes' => 0,
                'hidden_in_all_form_modes' => 0,
              ],
              'fields' => [
                'field_a' => [
                  'hidden_in_all_view_modes' => TRUE,
                  'hidden_in_all_form_modes' => FALSE,
                ],
                'field_b' => [
                  'hidden_in_all_view_modes' => FALSE,
                  'hidden_in_all_form_modes' => TRUE,
                ],
                'field_c' => [
                  'hidden_in_all_view_modes' => TRUE,
                  'hidden_in_all_form_modes' => FALSE,
                ],
              ],
              'view_modes' => ['default' => 'Default'],
              'form_modes' => ['default' => 'Default'],
            ],
          ],
        ],
      ],
      'totals' => [
        'entity_types' => 1,
        'bundles' => 1,
        'fields' => 10,
      ],
    ];

    $config = [
      'limits' => [
        'fields' => 30,
        'view_modes' => 5,
        'form_modes' => 2,
      ],
      'error_thresholds' => [
        'fields' => 36,
        'view_modes' => 6,
        'form_modes' => 2,
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'calculateScores',
      [$inventory, $config]
    );

    $factors = $result['factors'];

    // 3 notice fields: 100 - (3 * 2) = 94, but min is 70.
    $this->assertEquals(94, $factors['field_visibility']['score']);

    // No unused fields.
    $this->assertEquals(100, $factors['unused_fields']['score']);
  }

  /**
   * Tests calculateScores with view mode issues.
   *
   * Verifies that view_modes score is penalized when bundles
   * have too many active view modes.
   *
   * @covers ::calculateScores
   */
  public function testCalculateScoresWithViewModeIssues(): void {
    $viewModes = [];
    for ($i = 0; $i < 8; $i++) {
      $viewModes["mode_$i"] = "Mode $i";
    }

    $inventory = [
      'entity_types' => [
        'node' => [
          'bundles' => [
            'article' => [
              'stats' => [
                'field_count' => 5,
                'hidden_in_all_view_modes' => 0,
                'hidden_in_all_form_modes' => 0,
              ],
              'fields' => [],
              'view_modes' => $viewModes,
              'form_modes' => ['default' => 'Default'],
            ],
          ],
        ],
      ],
      'totals' => [
        'entity_types' => 1,
        'bundles' => 1,
        'fields' => 5,
      ],
    ];

    $config = [
      'limits' => [
        'fields' => 30,
        'view_modes' => 5,
        'form_modes' => 2,
      ],
      'error_thresholds' => [
        'fields' => 36,
        'view_modes' => 6,
        'form_modes' => 2,
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'calculateScores',
      [$inventory, $config]
    );

    // 8 view modes > 6 error threshold: critical -25.
    $this->assertEquals(
      75,
      $result['factors']['view_modes']['score']
    );
  }

  /**
   * Tests calculateScores with form mode issues.
   *
   * Verifies that form_modes score is penalized when bundles
   * have too many active form modes.
   *
   * @covers ::calculateScores
   */
  public function testCalculateScoresWithFormModeIssues(): void {
    $formModes = [
      'default' => 'Default',
      'register' => 'Register',
      'edit' => 'Edit',
    ];

    $inventory = [
      'entity_types' => [
        'node' => [
          'bundles' => [
            'article' => [
              'stats' => [
                'field_count' => 5,
                'hidden_in_all_view_modes' => 0,
                'hidden_in_all_form_modes' => 0,
              ],
              'fields' => [],
              'view_modes' => ['default' => 'Default'],
              'form_modes' => $formModes,
            ],
          ],
        ],
      ],
      'totals' => [
        'entity_types' => 1,
        'bundles' => 1,
        'fields' => 5,
      ],
    ];

    $config = [
      'limits' => [
        'fields' => 30,
        'view_modes' => 5,
        'form_modes' => 2,
      ],
      'error_thresholds' => [
        'fields' => 36,
        'view_modes' => 6,
        'form_modes' => 2,
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'calculateScores',
      [$inventory, $config]
    );

    // 3 form modes > 2 error threshold: critical -25.
    $this->assertEquals(
      75,
      $result['factors']['form_modes']['score']
    );
  }

  /**
   * Tests buildCheckContent for field_count with critical severity.
   *
   * Verifies that critical field count issues produce the correct
   * detail items with "Critical" status.
   *
   * @covers ::buildCheckContent
   * @covers ::buildFieldCountContent
   */
  public function testBuildCheckContentFieldCountCritical(): void {
    $this->componentBuilder->method('buildIssueListFromResults')
      ->willReturnCallback(function ($results, $message, $callback) {
        $item = $callback([
          'severity' => 'error',
          'code' => 'FIELDS_CRITICAL',
          'message' => 'Bundle has critical field count',
          'details' => [
            'entity_type' => 'node',
            'entity_type_label' => 'Content',
            'bundle' => 'article',
            'bundle_label' => 'Article',
            'field_count' => 50,
            'limit' => 30,
            'error_threshold' => 36,
            'severity_level' => 'error',
          ],
        ], $this->componentBuilder);
        return ['#type' => 'issue_list', 'test_item' => $item];
      });

    $data = [
      '_files' => [
        'field_count' => [
          'results' => [
            [
              'severity' => 'error',
              'code' => 'FIELDS_CRITICAL',
              'message' => 'Critical field count',
              'details' => [
                'entity_type' => 'node',
                'entity_type_label' => 'Content',
                'bundle' => 'article',
                'bundle_label' => 'Article',
                'field_count' => 50,
                'limit' => 30,
                'error_threshold' => 36,
                'severity_level' => 'error',
              ],
            ],
          ],
          'limits' => ['fields' => 30],
          'error_thresholds' => ['fields' => 36],
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent(
      'field_count',
      $data
    );
    $this->assertNotEmpty($result);
    $item = $result['test_item'];
    $this->assertEquals('FIELD_COUNT', $item['code']);
    $this->assertEquals('Critical', $item['label']);
    $this->assertEquals('error', $item['severity']);
    $this->assertEquals(
      'node:article',
      $item['file']
    );
    // Verify description contains the detail items HTML.
    $markup = $this->explanationText($item['description']);
    $this->assertStringContainsString('Field count', $markup);
    $this->assertStringContainsString('50', $markup);
    $this->assertStringContainsString('Limit', $markup);
    $this->assertStringContainsString('30', $markup);
    $this->assertStringContainsString(
      'Critical threshold',
      $markup
    );
  }

  /**
   * Tests buildCheckContent for display_architecture with data.
   *
   * Verifies the display architecture section renders properly.
   *
   * @covers ::buildCheckContent
   * @covers ::buildDisplayArchitectureContent
   */
  public function testBuildCheckContentDisplayArchitecture(): void {
    $this->componentBuilder->method('section')
      ->willReturn(['#type' => 'details']);
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);
    $this->componentBuilder->method('header')
      ->willReturn(['data' => 'Header']);
    $this->componentBuilder->method('cell')
      ->willReturn(['data' => 'Cell']);
    $this->componentBuilder->method('row')
      ->willReturn(['data' => ['Cell']]);

    $data = [
      '_files' => [
        'display_architecture' => [
          'architecture' => [
            'node' => [
              'article' => [
                'label' => 'Article',
                'view_displays' => [
                  'default' => [
                    'field_body' => [
                      'formatter' => 'text_default',
                      'weight' => 0,
                      'label' => 'hidden',
                    ],
                  ],
                ],
              ],
            ],
          ],
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent(
      'display_architecture',
      $data
    );
    $this->assertNotEmpty($result);
    $this->assertArrayHasKey('#type', $result);
    $this->assertEquals('container', $result['#type']);
  }

  /**
   * Tests buildCheckContent for inventory with data.
   *
   * Verifies the inventory section renders properly.
   *
   * @covers ::buildCheckContent
   * @covers ::buildInventoryContent
   */
  public function testBuildCheckContentInventory(): void {
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);
    $this->componentBuilder->method('header')
      ->willReturn(['data' => 'Header']);
    $this->componentBuilder->method('cell')
      ->willReturn(['data' => 'Cell']);
    $this->componentBuilder->method('row')
      ->willReturn(['data' => ['Cell']]);
    $this->componentBuilder->method('itemName')
      ->willReturn('Content');

    $data = [
      '_files' => [
        'inventory' => [
          'entity_types' => [
            'node' => [
              'label' => 'Content',
              'bundles' => [
                'article' => [
                  'label' => 'Article',
                  'stats' => ['field_count' => 10],
                  'view_modes' => ['default' => 'Default'],
                  'form_modes' => ['default' => 'Default'],
                ],
              ],
              'view_modes' => ['default' => 'Default'],
            ],
          ],
          'totals' => [
            'entity_types' => 1,
            'bundles' => 1,
            'fields' => 10,
          ],
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent(
      'inventory',
      $data
    );
    $this->assertNotEmpty($result);
    $this->assertArrayHasKey('#type', $result);
    $this->assertEquals('container', $result['#type']);
    $this->assertArrayHasKey('table', $result);
  }

  /**
   * Tests collectAllBundleIssues with multiple entity types.
   *
   * Verifies that issues are collected across multiple entity
   * types and bundles correctly.
   *
   * @covers ::buildSectionFiles
   */
  public function testCollectAllBundleIssuesMultipleTypes(): void {
    $inventory = [
      'entity_types' => [
        'node' => [
          'label' => 'Content',
          'bundles' => [
            'article' => [
              'label' => 'Article',
              'stats' => [
                'field_count' => 35,
                'hidden_in_all_view_modes' => 0,
                'hidden_in_all_form_modes' => 0,
              ],
              'fields' => [],
              'view_modes' => ['default' => 'Default'],
              'form_modes' => ['default' => 'Default'],
            ],
          ],
          'view_modes' => ['default' => 'Default'],
          'form_modes' => ['default' => 'Default'],
        ],
        'taxonomy_term' => [
          'label' => 'Taxonomy term',
          'bundles' => [
            'tags' => [
              'label' => 'Tags',
              'stats' => [
                'field_count' => 40,
                'hidden_in_all_view_modes' => 0,
                'hidden_in_all_form_modes' => 0,
              ],
              'fields' => [],
              'view_modes' => ['default' => 'Default'],
              'form_modes' => ['default' => 'Default'],
            ],
          ],
          'view_modes' => ['default' => 'Default'],
          'form_modes' => ['default' => 'Default'],
        ],
      ],
      'totals' => [
        'entity_types' => 2,
        'bundles' => 2,
        'fields' => 75,
      ],
    ];

    $config = [
      'limits' => [
        'fields' => 30,
        'view_modes' => 5,
        'form_modes' => 2,
      ],
      'error_thresholds' => [
        'fields' => 36,
        'view_modes' => 6,
        'form_modes' => 2,
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'buildSectionFiles',
      [$inventory, $config]
    );

    $fieldCountResults = $result['field_count']['results'] ?? [];
    $this->assertCount(2, $fieldCountResults);

    // Verify both entity types are present in details.
    $entityTypes = array_map(
      fn($r) => $r['details']['entity_type'],
      $fieldCountResults
    );
    $this->assertContains('node', $entityTypes);
    $this->assertContains('taxonomy_term', $entityTypes);
  }

  /**
   * Tests getActiveViewModes with active displays.
   *
   * Verifies that only enabled view displays are returned
   * as active modes.
   *
   * @covers ::getActiveViewModes
   */
  public function testGetActiveViewModesWithActive(): void {
    $activeDisplay = $this->createMock(
      EntityViewDisplayInterface::class
    );
    $activeDisplay->method('status')->willReturn(TRUE);

    $inactiveDisplay = $this->createMock(
      EntityViewDisplayInterface::class
    );
    $inactiveDisplay->method('status')->willReturn(FALSE);

    $display_storage = $this->createMock(
      EntityStorageInterface::class
    );
    $display_storage->method('load')
      ->willReturnCallback(function ($id) use (
        $activeDisplay,
        $inactiveDisplay
      ) {
        if ($id === 'node.article.default') {
          return $activeDisplay;
        }
        if ($id === 'node.article.teaser') {
          return $activeDisplay;
        }
        if ($id === 'node.article.full') {
          return $inactiveDisplay;
        }
        return NULL;
      });

    $this->entityTypeManager->method('getStorage')
      ->with('entity_view_display')
      ->willReturn($display_storage);

    $allViewModes = [
      'default' => 'Default',
      'teaser' => 'Teaser',
      'full' => 'Full',
    ];

    $result = $this->invokeProtectedMethod(
      'getActiveViewModes',
      ['node', 'article', $allViewModes]
    );

    $this->assertArrayHasKey('default', $result);
    $this->assertArrayHasKey('teaser', $result);
    $this->assertArrayNotHasKey('full', $result);
    $this->assertIsArray($result);
    $this->assertCount(2, $result);
  }

  /**
   * Tests getActiveFormModes with active displays.
   *
   * Verifies that only enabled form displays are returned
   * as active modes.
   *
   * @covers ::getActiveFormModes
   */
  public function testGetActiveFormModesWithActive(): void {
    $activeDisplay = $this->createMock(
      EntityFormDisplayInterface::class
    );
    $activeDisplay->method('status')->willReturn(TRUE);

    $display_storage = $this->createMock(
      EntityStorageInterface::class
    );
    $display_storage->method('load')
      ->willReturnCallback(function ($id) use ($activeDisplay) {
        if ($id === 'node.article.default') {
          return $activeDisplay;
        }
        return NULL;
      });

    $this->entityTypeManager->method('getStorage')
      ->with('entity_form_display')
      ->willReturn($display_storage);

    $allFormModes = [
      'default' => 'Default',
      'register' => 'Register',
    ];

    $result = $this->invokeProtectedMethod(
      'getActiveFormModes',
      ['node', 'article', $allFormModes]
    );

    $this->assertArrayHasKey('default', $result);
    $this->assertArrayNotHasKey('register', $result);
    $this->assertIsArray($result);
    $this->assertCount(1, $result);
  }

  /**
   * Tests analyzeBundleFields with multiple fields.
   *
   * Verifies correct stats and field data when analyzing
   * a bundle with multiple fields of mixed visibility.
   *
   * @covers ::analyzeBundleFields
   */
  public function testAnalyzeBundleFieldsMultipleFields(): void {
    $fieldVisible = $this->createMockFieldDefinition(
      'field_visible',
      'Visible',
      'string'
    );
    $fieldHidden = $this->createMockFieldDefinition(
      'field_hidden',
      'Hidden',
      'text'
    );

    $this->entityFieldManager->method('getFieldDefinitions')
      ->with('node', 'article')
      ->willReturn([
        'field_visible' => $fieldVisible,
        'field_hidden' => $fieldHidden,
      ]);

    $viewDisplay = $this->createMock(
      EntityViewDisplayInterface::class
    );
    $viewDisplay->method('getComponent')
      ->willReturnCallback(function ($name) {
        return $name === 'field_visible'
          ? ['type' => 'string', 'weight' => 0]
          : NULL;
      });

    $formDisplay = $this->createMock(
      EntityFormDisplayInterface::class
    );
    $formDisplay->method('getComponent')
      ->willReturnCallback(function ($name) {
        return $name === 'field_visible'
          ? ['type' => 'string_textfield', 'weight' => 0]
          : NULL;
      });

    $viewStorage = $this->createMock(EntityStorageInterface::class);
    $viewStorage->method('load')->willReturn($viewDisplay);

    $formStorage = $this->createMock(EntityStorageInterface::class);
    $formStorage->method('load')->willReturn($formDisplay);

    $this->entityTypeManager->method('getStorage')
      ->willReturnCallback(
        function ($type) use ($viewStorage, $formStorage) {
          return $type === 'entity_view_display'
            ? $viewStorage
            : $formStorage;
        }
      );

    $result = $this->invokeProtectedMethod('analyzeBundleFields', [
      'node',
      'article',
      ['label' => 'Article'],
      ['default' => 'Default'],
      ['default' => 'Default'],
    ]);

    $this->assertEquals(2, $result['stats']['field_count']);
    $this->assertEquals(
      1,
      $result['stats']['hidden_in_all_view_modes']
    );
    $this->assertEquals(
      1,
      $result['stats']['hidden_in_all_form_modes']
    );
    $this->assertFalse(
      $result['fields']['field_visible']['hidden_in_all_view_modes']
    );
    $this->assertTrue(
      $result['fields']['field_hidden']['hidden_in_all_view_modes']
    );
  }

  /**
   * Tests analyzeBundleFields with multiple view modes.
   *
   * Verifies field visibility across multiple view modes -
   * a field visible in one mode should not be marked hidden.
   *
   * @covers ::analyzeBundleFields
   */
  public function testAnalyzeBundleFieldsMultipleViewModes(): void {
    $field = $this->createMockFieldDefinition(
      'field_body',
      'Body',
      'text_long'
    );

    $this->entityFieldManager->method('getFieldDefinitions')
      ->with('node', 'article')
      ->willReturn(['field_body' => $field]);

    $defaultDisplay = $this->createMock(
      EntityViewDisplayInterface::class
    );
    $defaultDisplay->method('getComponent')
      ->with('field_body')
      ->willReturn(['type' => 'text_default', 'weight' => 0]);

    $teaserDisplay = $this->createMock(
      EntityViewDisplayInterface::class
    );
    $teaserDisplay->method('getComponent')
      ->with('field_body')
      ->willReturn(NULL);

    $viewStorage = $this->createMock(EntityStorageInterface::class);
    $viewStorage->method('load')
      ->willReturnCallback(
        function ($id) use ($defaultDisplay, $teaserDisplay) {
          if (str_ends_with($id, '.default')) {
            return $defaultDisplay;
          }
          return $teaserDisplay;
        }
      );

    $formDisplay = $this->createMock(
      EntityFormDisplayInterface::class
    );
    $formDisplay->method('getComponent')
      ->willReturn(['type' => 'text_textarea', 'weight' => 0]);

    $formStorage = $this->createMock(EntityStorageInterface::class);
    $formStorage->method('load')->willReturn($formDisplay);

    $this->entityTypeManager->method('getStorage')
      ->willReturnCallback(
        function ($type) use ($viewStorage, $formStorage) {
          return $type === 'entity_view_display'
            ? $viewStorage
            : $formStorage;
        }
      );

    $result = $this->invokeProtectedMethod('analyzeBundleFields', [
      'node',
      'article',
      ['label' => 'Article'],
      ['default' => 'Default', 'teaser' => 'Teaser'],
      ['default' => 'Default'],
    ]);

    $fieldInfo = $result['fields']['field_body'];
    // Visible in default view mode, so not hidden in all.
    $this->assertFalse($fieldInfo['hidden_in_all_view_modes']);
    // View mode data should have both modes.
    $this->assertArrayHasKey('default', $fieldInfo['view_modes']);
    $this->assertArrayHasKey('teaser', $fieldInfo['view_modes']);
    $this->assertTrue(
      $fieldInfo['view_modes']['default']['visible']
    );
    $this->assertFalse(
      $fieldInfo['view_modes']['teaser']['visible']
    );
  }

  /**
   * Tests analyze with fields that have unused and visibility issues.
   *
   * Full integration test via analyze() public method to ensure
   * private methods like collectAllBundleIssues,
   * collectFieldCountIssues, collectFieldVisibilityIssues,
   * assembleResultFiles, buildThresholdResultFile,
   * analyzeFieldDisplayVisibility, analyzeViewModeVisibility,
   * analyzeFormModeVisibility, and accumulateFieldVisibilityStats
   * are all exercised.
   *
   * @covers ::analyze
   * @covers ::buildSectionFiles
   * @covers ::collectAllBundleIssues
   * @covers ::collectFieldCountIssues
   * @covers ::collectFieldVisibilityIssues
   * @covers ::assembleResultFiles
   * @covers ::buildThresholdResultFile
   * @covers ::analyzeFieldDisplayVisibility
   * @covers ::analyzeViewModeVisibility
   * @covers ::analyzeFormModeVisibility
   * @covers ::accumulateFieldVisibilityStats
   * @covers ::accumulateBundleThresholdStats
   */
  public function testAnalyzeWithFieldIssues(): void {
    $this->setUpFieldsConfig([
      'max_fields_per_bundle' => 5,
      'max_view_modes' => 2,
      'max_form_modes' => 1,
    ]);

    $entityType = $this->createMockEntityType('node', 'Content');
    $this->entityTypeManager->method('getDefinitions')
      ->willReturn(['node' => $entityType]);
    $this->entityTypeBundleInfo->method('getBundleInfo')
      ->willReturn([
        'article' => ['label' => 'Article'],
      ]);

    // 7 fields total to exceed max_fields_per_bundle=5.
    $fields = [];
    for ($i = 1; $i <= 7; $i++) {
      $fields["field_$i"] = $this->createMockFieldDefinition(
        "field_$i",
        "Field $i",
        'string'
      );
    }
    $this->entityFieldManager->method('getFieldDefinitions')
      ->willReturn($fields);

    $this->entityDisplayRepository->method('getViewModeOptions')
      ->willReturn([
        'default' => 'Default',
        'teaser' => 'Teaser',
        'full' => 'Full',
      ]);
    $this->entityDisplayRepository->method('getFormModeOptions')
      ->willReturn([
        'default' => 'Default',
        'register' => 'Register',
      ]);

    // View display: field_1-5 visible, field_6/7 hidden.
    $viewDisplay = $this->createMock(
      EntityViewDisplayInterface::class
    );
    $viewDisplay->method('status')->willReturn(TRUE);
    $viewDisplay->method('getComponent')
      ->willReturnCallback(function ($name) {
        if (in_array($name, [
          'field_1', 'field_2', 'field_3',
          'field_4', 'field_5',
        ])) {
          return ['type' => 'string', 'weight' => 0];
        }
        return NULL;
      });
    $viewDisplay->method('getComponents')
      ->willReturn([
        'field_1' => [
          'type' => 'string',
          'weight' => 0,
          'label' => 'above',
        ],
        'field_2' => [
          'type' => 'string',
          'weight' => 1,
          'label' => 'hidden',
        ],
      ]);

    // Form display: field_1-5 visible, field_6 hidden,
    // field_7 hidden (so field_6 = not_displayed,
    // field_7 = unused).
    $formDisplay = $this->createMock(
      EntityFormDisplayInterface::class
    );
    $formDisplay->method('status')->willReturn(TRUE);
    $formDisplay->method('getComponent')
      ->willReturnCallback(function ($name) {
        if (in_array($name, [
          'field_1', 'field_2', 'field_3',
          'field_4', 'field_5', 'field_6',
        ])) {
          return ['type' => 'string_textfield', 'weight' => 0];
        }
        return NULL;
      });

    $viewStorage = $this->createMock(
      EntityStorageInterface::class
    );
    $viewStorage->method('load')->willReturn($viewDisplay);

    $formStorage = $this->createMock(
      EntityStorageInterface::class
    );
    $formStorage->method('load')->willReturn($formDisplay);

    $this->entityTypeManager->method('getStorage')
      ->willReturnCallback(
        function ($type) use ($viewStorage, $formStorage) {
          return $type === 'entity_view_display'
            ? $viewStorage
            : $formStorage;
        }
      );

    $result = $this->analyzer->analyze();

    $this->assertArrayHasKey('_files', $result);
    $files = $result['_files'];

    // field_7 is hidden in both view and form = unused.
    $this->assertGreaterThan(
      0,
      $files['unused_fields']['count']
    );

    // field_6 is hidden in view only = not_displayed.
    $this->assertGreaterThan(
      0,
      $files['field_visibility']['count']
    );

    // 7 fields > 5 limit = field_count issue.
    $this->assertNotEmpty($files['field_count']['results']);

    // 3 active view modes > 2 limit.
    $this->assertNotEmpty($files['view_modes']['results']);

    // 2 active form modes > 1 limit.
    $this->assertNotEmpty($files['form_modes']['results']);

    // Score factors present and penalized.
    $factors = $result['score']['factors'];
    $this->assertLessThan(
      100,
      $factors['unused_fields']['score']
    );
    $this->assertLessThan(
      100,
      $factors['field_count']['score']
    );
    $this->assertLessThan(
      100,
      $factors['view_modes']['score']
    );

    // Stats should be populated.
    $stats = $result['stats'];
    $this->assertGreaterThan(0, $stats['fields_unused']);
  }

  /**
   * Tests analyze with mode issues - critical thresholds.
   *
   * Exercises collectModeIssues, getModeTypeLabels, and
   * buildModeIssueMessage with critical severity.
   *
   * @covers ::analyze
   * @covers ::collectModeIssues
   * @covers ::getModeTypeLabels
   * @covers ::buildModeIssueMessage
   */
  public function testAnalyzeWithCriticalModeIssues(): void {
    $this->setUpFieldsConfig([
      'max_fields_per_bundle' => 30,
      'max_view_modes' => 2,
      'max_form_modes' => 1,
    ]);

    $entityType = $this->createMockEntityType('node', 'Content');
    $this->entityTypeManager->method('getDefinitions')
      ->willReturn(['node' => $entityType]);
    $this->entityTypeBundleInfo->method('getBundleInfo')
      ->willReturn([
        'article' => ['label' => 'Article'],
      ]);

    $this->entityFieldManager->method('getFieldDefinitions')
      ->willReturn([]);

    // Many view modes to exceed critical threshold.
    $viewModes = [];
    for ($i = 0; $i < 5; $i++) {
      $viewModes["mode_$i"] = "Mode $i";
    }
    $this->entityDisplayRepository->method('getViewModeOptions')
      ->willReturn($viewModes);
    $this->entityDisplayRepository->method('getFormModeOptions')
      ->willReturn(['default' => 'Default']);

    $viewDisplay = $this->createMock(
      EntityViewDisplayInterface::class
    );
    $viewDisplay->method('status')->willReturn(TRUE);
    $viewDisplay->method('getComponents')->willReturn([]);

    $formDisplay = $this->createMock(
      EntityFormDisplayInterface::class
    );
    $formDisplay->method('status')->willReturn(TRUE);

    $viewStorage = $this->createMock(
      EntityStorageInterface::class
    );
    $viewStorage->method('load')->willReturn($viewDisplay);

    $formStorage = $this->createMock(
      EntityStorageInterface::class
    );
    $formStorage->method('load')->willReturn($formDisplay);

    $this->entityTypeManager->method('getStorage')
      ->willReturnCallback(
        function ($type) use ($viewStorage, $formStorage) {
          return $type === 'entity_view_display'
            ? $viewStorage
            : $formStorage;
        }
      );

    $result = $this->analyzer->analyze();

    $files = $result['_files'];

    // 5 view modes > 2 limit, error threshold = 2.
    $viewResults = $files['view_modes']['results'] ?? [];
    $this->assertNotEmpty($viewResults);
    $this->assertEquals('error', $viewResults[0]['severity']);
    $this->assertStringContainsString(
      'VIEW_MODES',
      $viewResults[0]['code']
    );
    // Verify the message contains the mode label.
    $this->assertStringContainsString(
      'view modes',
      $viewResults[0]['message']
    );
  }

  /**
   * Tests analyze exercises display architecture collection.
   *
   * Exercises collectBundleDisplayArchitecture,
   * collectDisplayModeFields, and the inventory building
   * methods.
   *
   * @covers ::analyze
   * @covers ::collectDisplayArchitecture
   * @covers ::collectBundleDisplayArchitecture
   * @covers ::collectDisplayModeFields
   */
  public function testAnalyzeCollectsDisplayArchitecture(): void {
    $this->setUpFieldsConfig([
      'max_fields_per_bundle' => 30,
      'max_view_modes' => 5,
      'max_form_modes' => 2,
    ]);

    $entityType = $this->createMockEntityType('node', 'Content');
    $this->entityTypeManager->method('getDefinitions')
      ->willReturn(['node' => $entityType]);
    $this->entityTypeBundleInfo->method('getBundleInfo')
      ->willReturn([
        'article' => ['label' => 'Article'],
      ]);

    $field = $this->createMockFieldDefinition(
      'field_body',
      'Body',
      'text_long'
    );
    $this->entityFieldManager->method('getFieldDefinitions')
      ->willReturn(['field_body' => $field]);

    $this->entityDisplayRepository->method('getViewModeOptions')
      ->willReturn([
        'default' => 'Default',
        'teaser' => 'Teaser',
      ]);
    $this->entityDisplayRepository->method('getFormModeOptions')
      ->willReturn(['default' => 'Default']);

    $viewDisplay = $this->createMock(
      EntityViewDisplayInterface::class
    );
    $viewDisplay->method('status')->willReturn(TRUE);
    $viewDisplay->method('getComponent')
      ->willReturnCallback(function ($name) {
        if ($name === 'field_body') {
          return ['type' => 'text_default', 'weight' => 0];
        }
        return NULL;
      });
    $viewDisplay->method('getComponents')
      ->willReturn([
        'field_body' => [
          'type' => 'text_default',
          'weight' => 0,
          'label' => 'above',
        ],
      ]);

    $formDisplay = $this->createMock(
      EntityFormDisplayInterface::class
    );
    $formDisplay->method('status')->willReturn(TRUE);
    $formDisplay->method('getComponent')
      ->willReturn([
        'type' => 'text_textarea',
        'weight' => 0,
      ]);

    $viewStorage = $this->createMock(
      EntityStorageInterface::class
    );
    $viewStorage->method('load')->willReturn($viewDisplay);

    $formStorage = $this->createMock(
      EntityStorageInterface::class
    );
    $formStorage->method('load')->willReturn($formDisplay);

    $this->entityTypeManager->method('getStorage')
      ->willReturnCallback(
        function ($type) use ($viewStorage, $formStorage) {
          return $type === 'entity_view_display'
            ? $viewStorage
            : $formStorage;
        }
      );

    $result = $this->analyzer->analyze();

    $files = $result['_files'];

    // Display architecture should contain field formatter data.
    $architecture = $files['display_architecture']['architecture'];
    $this->assertArrayHasKey('node', $architecture);
    $this->assertArrayHasKey('article', $architecture['node']);

    $bundle = $architecture['node']['article'];
    $this->assertArrayHasKey('view_displays', $bundle);
    $this->assertEquals('Article', $bundle['label']);

    // Verify field formatter in display.
    $defaultDisplay = $bundle['view_displays']['default'];
    $this->assertArrayHasKey('field_body', $defaultDisplay);
    $this->assertEquals(
      'text_default',
      $defaultDisplay['field_body']['formatter']
    );

    // Inventory should contain entity type data.
    $this->assertArrayHasKey('node', $files['inventory']['entity_types']);
    $this->assertEquals(1, $files['inventory']['totals']['fields']);
  }

  /**
   * Tests buildCheckContent callbacks exercise description builders.
   *
   * Exercises buildUnusedFieldDescription, getUnusedFieldFixParts,
   * extractFieldDetails, buildVisibilityDescription,
   * getVisibilityIssueTypeLabel, getVisibilitySimpleLabel,
   * getVisibilityFixParts, buildFieldCountDetailItems,
   * buildThresholdDescription, and buildModeDetailItems.
   *
   * @covers ::buildCheckContent
   * @covers ::buildUnusedFieldsContent
   * @covers ::buildUnusedFieldIssueItem
   * @covers ::buildUnusedFieldDescription
   * @covers ::getUnusedFieldFixParts
   */
  public function testBuildCheckContentUnusedFieldDescriptionHtml(): void {
    $this->componentBuilder->method('buildIssueListFromResults')
      ->willReturnCallback(function ($results, $msg, $callback) {
        $item = $callback([
          'severity' => 'warning',
          'code' => 'FIELD_UNUSED',
          'message' => 'Unused',
          'details' => [
            'field_name' => 'field_old',
            'field_label' => 'Old Field',
            'field_type' => 'text_long',
            'entity_type' => 'node',
            'entity_type_label' => 'Content',
            'bundle' => 'page',
            'bundle_label' => 'Basic Page',
          ],
        ], $this->componentBuilder);
        return ['#type' => 'list', 'test_item' => $item];
      });

    $data = [
      '_files' => [
        'unused_fields' => [
          'results' => [['dummy' => TRUE]],
          'count' => 1,
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent(
      'unused_fields',
      $data
    );
    $item = $result['test_item'];

    // Verify description HTML content.
    $markup = $this->explanationText($item['description']);
    $this->assertStringContainsString('Entity type:', $markup);
    $this->assertStringContainsString('Content', $markup);
    $this->assertStringContainsString('node', $markup);
    $this->assertStringContainsString('Bundle:', $markup);
    $this->assertStringContainsString('Basic Page', $markup);
    $this->assertStringContainsString('Field:', $markup);
    $this->assertStringContainsString('Old Field', $markup);
    $this->assertStringContainsString('field_old', $markup);
    $this->assertStringContainsString('Field type:', $markup);
    $this->assertStringContainsString('text_long', $markup);
    // Fix parts should be present; the component adds the Problem label.
    $this->assertArrayHasKey('problem', $item['description']['#parts']);
    $this->assertStringContainsString('Solutions:', $markup);
    $this->assertStringContainsString(
      'Delete field:',
      $markup
    );
    $this->assertStringContainsString(
      'Programmatic use:',
      $markup
    );
  }

  /**
   * Tests buildCheckContent for visibility with not_displayed.
   *
   * Exercises extractFieldDetails, buildVisibilityDescription,
   * getVisibilityIssueTypeLabel, getVisibilityFixParts.
   *
   * @covers ::buildCheckContent
   * @covers ::buildVisibilityIssueItem
   * @covers ::extractFieldDetails
   * @covers ::buildVisibilityDescription
   * @covers ::getVisibilityIssueTypeLabel
   * @covers ::getVisibilityFixParts
   */
  public function testBuildCheckContentVisibilityDescriptionHtml(): void {
    $this->componentBuilder->method('buildIssueListFromResults')
      ->willReturnCallback(function ($results, $msg, $callback) {
        $item = $callback([
          'severity' => 'notice',
          'code' => 'FIELD_NOT_DISPLAYED',
          'message' => 'Not displayed',
          'details' => [
            'field_name' => 'field_internal',
            'field_label' => 'Internal Data',
            'field_type' => 'integer',
            'entity_type' => 'node',
            'entity_type_label' => 'Content',
            'bundle' => 'article',
            'bundle_label' => 'Article',
            'issue_type' => 'not_displayed',
          ],
        ], $this->componentBuilder);
        return ['#type' => 'list', 'test_item' => $item];
      });

    $data = [
      '_files' => [
        'field_visibility' => [
          'results' => [['dummy' => TRUE]],
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent(
      'field_visibility',
      $data
    );
    $item = $result['test_item'];

    $markup = $this->explanationText($item['description']);
    $this->assertStringContainsString('Entity type:', $markup);
    $this->assertStringContainsString('Content', $markup);
    $this->assertStringContainsString('Bundle:', $markup);
    $this->assertStringContainsString('Article', $markup);
    $this->assertStringContainsString('Field:', $markup);
    $this->assertStringContainsString('Internal Data', $markup);
    $this->assertStringContainsString('Issue:', $markup);
    $this->assertStringContainsString(
      'Not in any display mode',
      $markup
    );
    // Fix parts from getVisibilityFixParts.
    $this->assertStringContainsString(
      'Common scenarios:',
      $markup
    );
    $this->assertStringContainsString(
      'Only in form:',
      $markup
    );
    $this->assertStringContainsString(
      'Only in display:',
      $markup
    );
    // The component adds the Recommendation label.
    $this->assertArrayHasKey('recommendation', $item['description']['#parts']);

    // Labels.
    $this->assertEquals('Not displayed', $item['label']);
    $this->assertEquals('VISIBILITY', $item['code']);
    $this->assertEquals('notice', $item['severity']);
  }

  /**
   * Tests buildCheckContent for field_count detail items.
   *
   * Exercises buildFieldCountDetailItems and
   * buildThresholdDescription.
   *
   * @covers ::buildCheckContent
   * @covers ::buildFieldCountContent
   * @covers ::buildThresholdIssueItem
   * @covers ::buildFieldCountDetailItems
   * @covers ::buildThresholdDescription
   */
  public function testBuildCheckContentFieldCountDetailItems(): void {
    $this->componentBuilder->method('buildIssueListFromResults')
      ->willReturnCallback(function ($results, $msg, $callback) {
        $item = $callback([
          'severity' => 'warning',
          'code' => 'FIELDS_OVER_LIMIT',
          'message' => 'Over limit',
          'details' => [
            'entity_type' => 'node',
            'entity_type_label' => 'Content',
            'bundle' => 'article',
            'bundle_label' => 'Article',
            'field_count' => 35,
            'limit' => 30,
            'error_threshold' => 36,
            'severity_level' => 'warning',
          ],
        ], $this->componentBuilder);
        return ['#type' => 'list', 'test_item' => $item];
      });

    $data = [
      '_files' => [
        'field_count' => [
          'results' => [['dummy' => TRUE]],
          'limits' => ['fields' => 30],
          'error_thresholds' => ['fields' => 36],
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent(
      'field_count',
      $data
    );
    $item = $result['test_item'];

    $markup = $this->explanationText($item['description']);
    // buildFieldCountDetailItems adds these.
    $this->assertStringContainsString('Field count', $markup);
    $this->assertStringContainsString('35', $markup);
    $this->assertStringContainsString('Limit', $markup);
    $this->assertStringContainsString('30', $markup);
    $this->assertStringContainsString(
      'Critical threshold',
      $markup
    );
    $this->assertStringContainsString('36', $markup);
    $this->assertStringContainsString('Over limit', $markup);
    // buildThresholdDescription adds entity/bundle.
    $this->assertStringContainsString('Entity type:', $markup);
    $this->assertStringContainsString('Bundle:', $markup);
    // Fix parts.
    $this->assertStringContainsString(
      'Use Paragraphs:',
      $markup
    );
    // File identifier.
    $this->assertEquals('node:article', $item['file']);
    // Over limit label.
    $this->assertEquals('Over limit', $item['label']);
  }

  /**
   * Tests buildCheckContent for view_modes mode detail items.
   *
   * Exercises buildModeDetailItems with view mode data.
   *
   * @covers ::buildCheckContent
   * @covers ::buildViewModesContent
   * @covers ::buildModeDetailItems
   */
  public function testBuildCheckContentViewModesDetailItems(): void {
    $this->componentBuilder->method('buildIssueListFromResults')
      ->willReturnCallback(function ($results, $msg, $callback) {
        $item = $callback([
          'severity' => 'warning',
          'code' => 'VIEW_MODES_OVER_LIMIT',
          'message' => 'Too many modes',
          'details' => [
            'entity_type' => 'node',
            'entity_type_label' => 'Content',
            'bundle' => 'article',
            'bundle_label' => 'Article',
            'view_mode_count' => 8,
            'limit' => 5,
            'error_threshold' => 6,
            'view_modes' => [
              'default', 'teaser', 'full',
              'search', 'rss',
            ],
            'severity_level' => 'warning',
          ],
        ], $this->componentBuilder);
        return ['#type' => 'list', 'test_item' => $item];
      });

    $data = [
      '_files' => [
        'view_modes' => [
          'results' => [['dummy' => TRUE]],
          'limits' => ['view_modes' => 5],
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent(
      'view_modes',
      $data
    );
    $item = $result['test_item'];

    $markup = $this->explanationText($item['description']);
    $this->assertStringContainsString(
      'View mode count',
      $markup
    );
    $this->assertStringContainsString('8', $markup);
    $this->assertStringContainsString('Limit', $markup);
    $this->assertStringContainsString('5', $markup);
    $this->assertStringContainsString(
      'Critical threshold',
      $markup
    );
    $this->assertStringContainsString('View modes', $markup);
    $this->assertStringContainsString('default', $markup);
    $this->assertStringContainsString('teaser', $markup);
  }

  /**
   * Tests buildCheckContent for form_modes mode detail items.
   *
   * Exercises buildModeDetailItems with form mode data.
   *
   * @covers ::buildCheckContent
   * @covers ::buildFormModesContent
   * @covers ::buildModeDetailItems
   */
  public function testBuildCheckContentFormModesDetailItems(): void {
    $this->componentBuilder->method('buildIssueListFromResults')
      ->willReturnCallback(function ($results, $msg, $callback) {
        $item = $callback([
          'severity' => 'warning',
          'code' => 'FORM_MODES_OVER_LIMIT',
          'message' => 'Too many form modes',
          'details' => [
            'entity_type' => 'node',
            'entity_type_label' => 'Content',
            'bundle' => 'article',
            'bundle_label' => 'Article',
            'form_mode_count' => 4,
            'limit' => 2,
            'error_threshold' => 3,
            'form_modes' => ['default', 'register', 'admin'],
            'severity_level' => 'warning',
          ],
        ], $this->componentBuilder);
        return ['#type' => 'list', 'test_item' => $item];
      });

    $data = [
      '_files' => [
        'form_modes' => [
          'results' => [['dummy' => TRUE]],
          'limits' => ['form_modes' => 2],
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent(
      'form_modes',
      $data
    );
    $item = $result['test_item'];

    $markup = $this->explanationText($item['description']);
    $this->assertStringContainsString(
      'Form mode count',
      $markup
    );
    $this->assertStringContainsString('4', $markup);
    $this->assertStringContainsString('Form modes', $markup);
    $this->assertStringContainsString('default', $markup);
    $this->assertStringContainsString('register', $markup);
    $this->assertStringContainsString('admin', $markup);
  }

  /**
   * Tests buildDisplayArchitectureContent builds headers and rows.
   *
   * Exercises buildBundleArchitectureSection,
   * buildArchitectureHeaders, and buildArchitectureRows.
   *
   * @covers ::buildDisplayArchitectureContent
   * @covers ::buildBundleArchitectureSection
   * @covers ::buildArchitectureHeaders
   * @covers ::buildArchitectureRows
   */
  public function testBuildArchitectureHeadersAndRows(): void {
    $headerCalls = [];
    $cellCalls = [];
    $rowCalls = [];

    $this->componentBuilder->method('header')
      ->willReturnCallback(function ($label) use (&$headerCalls) {
        $headerCalls[] = $label;
        return ['data' => $label, '#type' => 'header'];
      });
    $this->componentBuilder->method('cell')
      ->willReturnCallback(function ($content) use (&$cellCalls) {
        $cellCalls[] = $content;
        return ['data' => $content, '#type' => 'cell'];
      });
    $this->componentBuilder->method('row')
      ->willReturnCallback(function ($cells) use (&$rowCalls) {
        $rowCalls[] = $cells;
        return ['data' => $cells, '#type' => 'row'];
      });
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);
    $this->componentBuilder->method('section')
      ->willReturnCallback(function ($title, $content) {
        return [
          '#type' => 'details',
          '#title' => $title,
          'content' => $content,
        ];
      });

    $files = [
      'display_architecture' => [
        'architecture' => [
          'node' => [
            'article' => [
              'label' => 'Article',
              'view_displays' => [
                'default' => [
                  'field_body' => [
                    'formatter' => 'text_default',
                    'weight' => 0,
                    'label' => 'hidden',
                  ],
                  'field_image' => [
                    'formatter' => 'hidden',
                    'weight' => NULL,
                    'label' => 'hidden',
                  ],
                ],
                'teaser' => [
                  'field_body' => [
                    'formatter' => 'text_summary',
                    'weight' => 0,
                    'label' => 'hidden',
                  ],
                  'field_image' => [
                    'formatter' => 'image',
                    'weight' => 1,
                    'label' => 'hidden',
                  ],
                ],
              ],
            ],
          ],
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'buildDisplayArchitectureContent',
      [$files]
    );

    // Headers: "Field" + one per view mode.
    $this->assertContains('Field', $headerCalls);
    $this->assertContains('default', $headerCalls);
    $this->assertContains('teaser', $headerCalls);

    // Cells: field names + formatters (hidden = "—").
    $this->assertContains('field_body', $cellCalls);
    $this->assertContains('field_image', $cellCalls);
    $this->assertContains('text_default', $cellCalls);
    $this->assertContains('text_summary', $cellCalls);

    // Hidden fields show as dash.
    $this->assertContains("\u{2014}", $cellCalls);
    $this->assertContains('image', $cellCalls);

    // Two rows (one per field).
    $this->assertCount(2, $rowCalls);

    // Section title should contain bundle label.
    $this->assertArrayHasKey('arch_node_article', $result);
    $section = $result['arch_node_article'];
    $this->assertStringContainsString('Article', $section['#title']);
    $this->assertStringContainsString(
      'node:article',
      $section['#title']
    );
  }

  /**
   * Tests buildInventoryContent builds overview table and details.
   *
   * Exercises buildInventoryContentBase,
   * buildInventoryOverviewTable, buildInventoryBundleDetail,
   * getBundleDetailHeaders, buildBundleDetailRows,
   * and buildInfoTextElement.
   *
   * @covers ::buildInventoryContent
   * @covers ::buildInventoryContentBase
   * @covers ::buildInventoryOverviewTable
   * @covers ::buildInventoryBundleDetail
   * @covers ::buildBundleDetailRows
   */
  public function testBuildInventoryContentOverviewAndDetails(): void {
    $itemNameCalls = [];
    $cellCalls = [];
    $rowCalls = [];

    $this->componentBuilder->method('header')
      ->willReturnCallback(function ($label) {
        return ['data' => $label];
      });
    $this->componentBuilder->method('cell')
      ->willReturnCallback(function ($content) use (&$cellCalls) {
        $cellCalls[] = $content;
        return ['data' => $content];
      });
    $this->componentBuilder->method('row')
      ->willReturnCallback(function ($cells) use (&$rowCalls) {
        $rowCalls[] = $cells;
        return ['data' => $cells];
      });
    $this->componentBuilder->method('itemName')
      ->willReturnCallback(
        function ($label, $machine) use (&$itemNameCalls) {
          $itemNameCalls[] = [
            'label' => $label,
            'machine' => $machine,
          ];
          return "$label ($machine)";
        }
      );
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);
    $this->componentBuilder->method('section')
      ->willReturnCallback(function ($title, $content) {
        return [
          '#type' => 'details',
          '#title' => $title,
        ];
      });

    $files = [
      'inventory' => [
        'entity_types' => [
          'node' => [
            'label' => 'Content',
            'bundles' => [
              'article' => [
                'label' => 'Article',
                'stats' => ['field_count' => 15],
                'view_modes' => [
                  'default' => 'Default',
                  'teaser' => 'Teaser',
                ],
                'form_modes' => ['default' => 'Default'],
              ],
              'page' => [
                'label' => 'Basic Page',
                'stats' => ['field_count' => 8],
                'view_modes' => ['default' => 'Default'],
                'form_modes' => ['default' => 'Default'],
              ],
              'event' => [
                'label' => 'Event',
                'stats' => ['field_count' => 20],
                'view_modes' => [
                  'default' => 'Default',
                  'full' => 'Full',
                ],
                'form_modes' => ['default' => 'Default'],
              ],
            ],
            'view_modes' => ['default' => 'Default'],
          ],
        ],
        'totals' => [
          'entity_types' => 1,
          'bundles' => 3,
          'fields' => 43,
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'buildInventoryContent',
      [$files]
    );

    $this->assertArrayHasKey('#type', $result);
    $this->assertEquals('container', $result['#type']);

    // Summary text should contain totals.
    $this->assertArrayHasKey('summary', $result);
    $summaryValue = (string) $result['summary']['#value'];
    $this->assertStringContainsString('1', $summaryValue);
    $this->assertStringContainsString('3', $summaryValue);
    $this->assertStringContainsString('43', $summaryValue);

    // Overview table should be present.
    $this->assertArrayHasKey('table', $result);

    // Bundle detail section should be present (3 bundles > 1).
    $this->assertArrayHasKey('bundle_detail_node', $result);

    // itemName should have been called for overview row.
    $overviewNames = array_filter(
      $itemNameCalls,
      fn($c) => $c['machine'] === 'node'
    );
    $this->assertNotEmpty($overviewNames);

    // Bundle detail rows: itemName should include bundles.
    $bundleNames = array_map(
      fn($c) => $c['machine'],
      $itemNameCalls
    );
    $this->assertContains('article', $bundleNames);
    $this->assertContains('page', $bundleNames);
    $this->assertContains('event', $bundleNames);
  }

  /**
   * Tests buildInventoryContent empty state.
   *
   * Exercises buildInventoryEmptyState.
   *
   * @covers ::buildInventoryContent
   * @covers ::buildInventoryEmptyState
   */
  public function testBuildInventoryContentEmptyState(): void {
    $this->componentBuilder->method('message')
      ->willReturn([
        '#type' => 'html_tag',
        '#tag' => 'div',
        '#value' => 'No entity types found.',
      ]);

    $files = [
      'inventory' => [
        'entity_types' => [],
        'totals' => [
          'entity_types' => 0,
          'bundles' => 0,
          'fields' => 0,
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod(
      'buildInventoryContent',
      [$files]
    );

    $this->assertArrayHasKey('#type', $result);
    $this->assertEquals('container', $result['#type']);
    $this->assertArrayHasKey('info', $result);
    $this->assertArrayHasKey('message', $result);
    // Should NOT have summary or table.
    $this->assertArrayNotHasKey('summary', $result);
    $this->assertArrayNotHasKey('table', $result);
  }

  /**
   * Tests analyze with form mode issues exercising form mode path.
   *
   * Exercises collectModeIssues and buildModeIssueMessage for
   * form modes specifically.
   *
   * @covers ::analyze
   * @covers ::collectModeIssues
   * @covers ::getModeTypeLabels
   * @covers ::buildModeIssueMessage
   */
  public function testAnalyzeFormModeIssues(): void {
    $this->setUpFieldsConfig([
      'max_fields_per_bundle' => 30,
      'max_view_modes' => 10,
      'max_form_modes' => 1,
    ]);

    $entityType = $this->createMockEntityType('node', 'Content');
    $this->entityTypeManager->method('getDefinitions')
      ->willReturn(['node' => $entityType]);
    $this->entityTypeBundleInfo->method('getBundleInfo')
      ->willReturn([
        'article' => ['label' => 'Article'],
      ]);

    $this->entityFieldManager->method('getFieldDefinitions')
      ->willReturn([]);

    $this->entityDisplayRepository->method('getViewModeOptions')
      ->willReturn(['default' => 'Default']);

    $formModes = [
      'default' => 'Default',
      'register' => 'Register',
    ];
    $this->entityDisplayRepository->method('getFormModeOptions')
      ->willReturn($formModes);

    $viewDisplay = $this->createMock(
      EntityViewDisplayInterface::class
    );
    $viewDisplay->method('status')->willReturn(TRUE);
    $viewDisplay->method('getComponents')->willReturn([]);

    $formDisplay = $this->createMock(
      EntityFormDisplayInterface::class
    );
    $formDisplay->method('status')->willReturn(TRUE);

    $viewStorage = $this->createMock(
      EntityStorageInterface::class
    );
    $viewStorage->method('load')->willReturn($viewDisplay);

    $formStorage = $this->createMock(
      EntityStorageInterface::class
    );
    $formStorage->method('load')->willReturn($formDisplay);

    $this->entityTypeManager->method('getStorage')
      ->willReturnCallback(
        function ($type) use ($viewStorage, $formStorage) {
          return $type === 'entity_view_display'
            ? $viewStorage
            : $formStorage;
        }
      );

    $result = $this->analyzer->analyze();

    $files = $result['_files'];

    // 2 active form modes > 1 limit, threshold = 1.
    $formResults = $files['form_modes']['results'] ?? [];
    $this->assertNotEmpty($formResults);
    $this->assertStringContainsString(
      'FORM_MODES',
      $formResults[0]['code']
    );
    $this->assertStringContainsString(
      'form modes',
      $formResults[0]['message']
    );
  }

  /**
   * Tests that mode issue messages are plain text, escaped only once.
   *
   * @covers ::buildModeIssueMessage
   */
  public function testModeIssueMessageIsPlainText(): void {
    $context = ['bundle_full_label' => 'Content:Tom & "Jerry" <x>\'s'];
    $this->assertSame(
      'Bundle "Content:Tom & "Jerry" <x>\'s" has 9 view modes (limit: 5, critical: 7).',
      $this->invokeProtectedMethod('buildModeIssueMessage', [TRUE, $context, 9, 'view modes', 5, 7])
    );
  }

}
