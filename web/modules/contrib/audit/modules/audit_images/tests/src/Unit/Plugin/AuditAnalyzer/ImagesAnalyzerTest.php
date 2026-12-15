<?php

declare(strict_types=1);

namespace Drupal\Tests\audit_images\Unit\Plugin\AuditAnalyzer;

use Drupal\audit\Service\AuditComponentBuilder;
use Drupal\audit\Service\AuditRunner;
use Drupal\audit_images\Plugin\AuditAnalyzer\ImagesAnalyzer;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\Entity\Display\EntityViewDisplayInterface;
use Drupal\Core\Entity\EntityDisplayRepositoryInterface;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeBundleInfoInterface;
use Drupal\Core\Entity\Query\QueryInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Tests\UnitTestCase;
use Drupal\image\ImageEffectInterface;
use Drupal\Tests\audit\Unit\AnalyzerReflectionTrait;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Unit tests for ImagesAnalyzer plugin.
 *
 * Tests image configuration analysis including styles,
 * responsive images, breakpoints, and score calculation.
 *
 * @coversDefaultClass \Drupal\audit_images\Plugin\AuditAnalyzer\ImagesAnalyzer
 * @group audit
 */
#[Group('audit')]
#[AllowMockObjectsWithoutExpectations]
class ImagesAnalyzerTest extends UnitTestCase {

  use AnalyzerReflectionTrait;

  /**
   * The mocked entity type manager.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected EntityTypeManagerInterface $entityTypeManager;

  /**
   * The mocked entity field manager.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\Core\Entity\EntityFieldManagerInterface
   */
  protected EntityFieldManagerInterface $entityFieldManager;

  /**
   * The mocked entity type bundle info.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\Core\Entity\EntityTypeBundleInfoInterface
   */
  protected EntityTypeBundleInfoInterface $entityTypeBundleInfo;

  /**
   * The mocked entity display repository.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\Core\Entity\EntityDisplayRepositoryInterface
   */
  protected EntityDisplayRepositoryInterface $entityDisplayRepository;

  /**
   * The mocked module handler.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\Core\Extension\ModuleHandlerInterface
   */
  protected ModuleHandlerInterface $moduleHandler;

  /**
   * The mocked component builder.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\audit\Service\AuditComponentBuilder
   */
  protected AuditComponentBuilder $componentBuilder;

  /**
   * The analyzer under test.
   *
   * @var \Drupal\audit_images\Plugin\AuditAnalyzer\ImagesAnalyzer
   */
  protected ImagesAnalyzer $analyzer;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->entityTypeManager = $this->createMock(EntityTypeManagerInterface::class);
    $this->entityFieldManager = $this->createMock(EntityFieldManagerInterface::class);
    $this->entityTypeBundleInfo = $this->createMock(EntityTypeBundleInfoInterface::class);
    $this->entityDisplayRepository = $this->createMock(EntityDisplayRepositoryInterface::class);
    $this->moduleHandler = $this->createMock(ModuleHandlerInterface::class);
    $this->componentBuilder = $this->createMock(AuditComponentBuilder::class);

    $plugin_definition = [
      'id' => 'images',
      'label' => 'Images Audit',
      'description' => 'Analyzes image display configuration including image styles, responsive styles, breakpoints, and field formatters.',
      'menu_title' => 'Images',
      'output_directory' => 'images',
      'weight' => 3,
    ];

    $this->analyzer = new ImagesAnalyzer(
      [],
      'images',
      $plugin_definition,
    );

    // Inject dependencies via reflection.
    $this->setProtectedProperty('entityTypeManager', $this->entityTypeManager);
    $this->setProtectedProperty('entityFieldManager', $this->entityFieldManager);
    $this->setProtectedProperty('entityTypeBundleInfo', $this->entityTypeBundleInfo);
    $this->setProtectedProperty('entityDisplayRepository', $this->entityDisplayRepository);
    $this->setProtectedProperty('moduleHandler', $this->moduleHandler);
    $this->setProtectedProperty('ui', $this->componentBuilder);
    $this->setUpConfig();

    // Set up string translation using UnitTestCase helper.
    // @phpstan-ignore argument.type
    $this->analyzer->setStringTranslation($this->getStringTranslationStub());
  }

  /**
   * Injects a config factory with the audit and images settings.
   *
   * @param string $not_needed_modules
   *   The audit.settings not_needed_modules value.
   */
  protected function setUpConfig(string $not_needed_modules = ''): void {
    $audit_config = $this->createMock(ImmutableConfig::class);
    $audit_config->method('get')->willReturnCallback(
      fn (string $key) => $key === 'not_needed_modules' ? $not_needed_modules : NULL
    );
    $images_config = $this->createMock(ImmutableConfig::class);
    $images_config->method('get')->willReturnCallback(
      fn (string $key) => $key === 'require_responsive_image' ? TRUE : NULL
    );
    $config_factory = $this->createMock(ConfigFactoryInterface::class);
    $config_factory->method('get')->willReturnCallback(
      fn (string $name) => $name === 'audit.settings' ? $audit_config : $images_config
    );
    $this->setProtectedProperty('configFactory', $config_factory);
  }

  /**
   * Creates a mock image style entity.
   *
   * @param string $id
   *   The style ID.
   * @param string $label
   *   The style label.
   * @param list<object> $effects
   *   The effects array.
   *
   * @return object
   *   The mock image style entity.
   */
  protected function createMockImageStyle(string $id, string $label, array $effects = []): object {
    return new class ($id, $label, $effects) {

      /**
       * Constructs a new mock image style.
       *
       * @param string $id
       *   The style ID.
       * @param string $label
       *   The style label.
       * @param list<object> $effects
       *   The effects array.
       */
      public function __construct(
        private string $id,
        private string $label,
        private array $effects,
      ) {
      }

      /**
       * Returns the style ID.
       *
       * @return string
       *   The style ID.
       */
      public function id(): string {
        return $this->id;
      }

      /**
       * Returns the style label.
       *
       * @return string
       *   The style label.
       */
      public function label(): string {
        return $this->label;
      }

      /**
       * Returns the effects.
       *
       * @return list<object>
       *   The effects array.
       */
      public function getEffects(): array {
        return $this->effects;
      }

    };
  }

  /**
   * Creates a mock responsive image style entity.
   *
   * @param string $id
   *   The style ID.
   * @param string $label
   *   The style label.
   * @param list<array<string, mixed>> $mappings
   *   The image style mappings.
   * @param string $fallback
   *   The fallback image style.
   *
   * @return object
   *   The mock responsive image style entity.
   */
  protected function createMockResponsiveStyle(string $id, string $label, array $mappings = [], string $fallback = ''): object {
    return new class ($id, $label, $mappings, $fallback) {

      /**
       * Constructs a new mock responsive style.
       *
       * @param string $id
       *   The style ID.
       * @param string $label
       *   The style label.
       * @param list<array<string, mixed>> $mappings
       *   The image style mappings.
       * @param string $fallback
       *   The fallback image style.
       */
      public function __construct(
        private string $id,
        private string $label,
        private array $mappings,
        private string $fallback,
      ) {
      }

      /**
       * Returns the style ID.
       *
       * @return string
       *   The style ID.
       */
      public function id(): string {
        return $this->id;
      }

      /**
       * Returns the style label.
       *
       * @return string
       *   The style label.
       */
      public function label(): string {
        return $this->label;
      }

      /**
       * Returns the breakpoint group.
       *
       * @return string
       *   The breakpoint group.
       */
      public function getBreakpointGroup(): string {
        return 'responsive_image';
      }

      /**
       * Returns the fallback image style.
       *
       * @return string
       *   The fallback image style.
       */
      public function getFallbackImageStyle(): string {
        return $this->fallback;
      }

      /**
       * Returns the image style mappings.
       *
       * @return list<array<string, mixed>>
       *   The image style mappings.
       */
      public function getImageStyleMappings(): array {
        return $this->mappings;
      }

    };
  }

  /**
   * Creates a mock filter format entity.
   *
   * @param string $id
   *   The format ID.
   * @param string $label
   *   The format label.
   * @param array<string, mixed> $filters
   *   The filters configuration.
   *
   * @return object
   *   The mock filter format entity.
   */
  protected function createMockFilterFormat(string $id, string $label, array $filters = []): object {
    return new class ($id, $label, $filters) {

      /**
       * Constructs a new mock filter format.
       *
       * @param string $id
       *   The format ID.
       * @param string $label
       *   The format label.
       * @param array<string, mixed> $filters
       *   The filters configuration.
       */
      public function __construct(
        private string $id,
        private string $label,
        private array $filters,
      ) {
      }

      /**
       * Returns the format ID.
       */
      public function id(): string {
        return $this->id;
      }

      /**
       * Returns the format label.
       */
      public function label(): string {
        return $this->label;
      }

      /**
       * Returns the filters.
       */
      public function get(string $key): mixed {
        return $this->filters;
      }

    };
  }

  /**
   * Creates a mock entity view display.
   *
   * @param string $entity_type_id
   *   The entity type ID.
   * @param string $bundle_id
   *   The bundle ID.
   * @param string $view_mode
   *   The view mode.
   * @param bool $status
   *   The display status.
   * @param array<string, array<string, mixed>> $components
   *   The field components.
   *
   * @return \Drupal\Core\Entity\Display\EntityViewDisplayInterface
   *   The mock display.
   */
  protected function createMockViewDisplay(string $entity_type_id, string $bundle_id, string $view_mode, bool $status = TRUE, array $components = []): EntityViewDisplayInterface {
    $display = $this->createMock(EntityViewDisplayInterface::class);
    $display->method('status')->willReturn($status);
    $display->method('getComponents')->willReturn($components);
    $display->method('getComponent')->willReturnCallback(function (string $field_name) use ($components) {
      return $components[$field_name] ?? NULL;
    });
    $display->method('getTargetBundle')->willReturn($bundle_id);
    return $display;
  }

  /**
   * Sets up the entity type manager with mock storage.
   *
   * @param string $entity_type
   *   The entity type.
   * @param list<object> $entities
   *   Array of mock entities.
   */
  protected function setUpEntityStorage(string $entity_type, array $entities): void {
    $storage = $this->createMock(EntityStorageInterface::class);
    $storage->method('loadMultiple')
      ->willReturn($entities);

    $this->entityTypeManager->method('getStorage')
      ->with($entity_type)
      ->willReturn($storage);
  }

  /**
   * Tests analyze with no entities.
   *
   * @covers ::analyze
   * @covers ::analyzeModules
   * @covers ::analyzeImageStyles
   * @covers ::analyzeResponsiveStyles
   * @covers ::analyzeImageFields
   * @covers ::getContentEntityTypes
   * @covers ::analyzeCkeditorStyles
   * @covers ::analyzeUnusedStyles
   * @covers ::collectUsedImageStyles
   * @covers ::findUnusedImageStyles
   * @covers ::findUnusedResponsiveStyles
   * @covers ::buildImageStylesSummary
   * @covers ::collectStyleUsageContext
   * @covers ::collectResponsiveStyleUsage
   * @covers ::analyzeLazyLoading
   * @covers ::calculateScores
   * @covers ::calculateModulesFactor
   * @covers ::calculateImageFieldsFactor
   * @covers ::calculateUnusedStylesFactor
   * @covers ::calculateLazyLoadingFactor
   * @covers ::buildModulesFile
   * @covers ::buildImageStylesFile
   * @covers ::buildResponsiveStylesFile
   * @covers ::buildCkeditorStylesFile
   * @covers ::buildUnusedStylesFile
   * @covers ::buildLazyLoadingFile
   * @covers ::buildImageFieldsFile
   * @covers ::buildImageFieldsIssuesFile
   * @covers ::countBySeverity
   */
  public function testAnalyzeWithNoEntities(): void {
    $this->moduleHandler->method('moduleExists')
      ->willReturn(FALSE);

    $this->setUpEntityStorage('image_style', []);
    $this->entityTypeManager->method('getDefinitions')
      ->willReturn([]);

    $result = $this->analyzer->analyze();

    $this->assertArrayHasKey('_files', $result);
    $this->assertArrayHasKey('score', $result);
    $this->assertArrayHasKey('stats', $result);
    $this->assertArrayHasKey('data', $result);

    // Verify score factors are present.
    $this->assertArrayHasKey('factors', $result['score']);
    $factors = $result['score']['factors'];
    $this->assertArrayHasKey('modules', $factors);
    $this->assertArrayHasKey('image_fields', $factors);
    $this->assertArrayHasKey('unused_styles', $factors);
    $this->assertArrayHasKey('lazy_loading', $factors);
  }

  /**
   * Tests analyze with image styles.
   *
   * @covers ::analyze
   * @covers ::analyzeModules
   * @covers ::analyzeImageStyles
   * @covers ::analyzeResponsiveStyles
   * @covers ::analyzeImageFields
   * @covers ::getContentEntityTypes
   * @covers ::analyzeCkeditorStyles
   * @covers ::analyzeUnusedStyles
   * @covers ::collectUsedImageStyles
   * @covers ::findUnusedImageStyles
   * @covers ::findUnusedResponsiveStyles
   * @covers ::buildImageStylesSummary
   * @covers ::collectStyleUsageContext
   * @covers ::collectResponsiveStyleUsage
   * @covers ::buildStyleSummaryEntry
   * @covers ::analyzeLazyLoading
   * @covers ::calculateScores
   * @covers ::calculateModulesFactor
   * @covers ::calculateImageFieldsFactor
   * @covers ::calculateUnusedStylesFactor
   * @covers ::calculateLazyLoadingFactor
   * @covers ::buildModulesFile
   * @covers ::buildImageStylesFile
   * @covers ::buildResponsiveStylesFile
   * @covers ::buildCkeditorStylesFile
   * @covers ::buildUnusedStylesFile
   * @covers ::buildLazyLoadingFile
   * @covers ::buildImageFieldsFile
   * @covers ::buildImageFieldsIssuesFile
   * @covers ::countBySeverity
   */
  public function testAnalyzeWithImageStyles(): void {
    $this->moduleHandler->method('moduleExists')
      ->willReturn(FALSE);

    $effects = [
      new class {

        /**
         * Gets the plugin ID.
         *
         * @return string
         *   The plugin ID.
         */
        public function getPluginId(): string {
          return 'image_scale';
        }

        /**
         * Gets the label.
         *
         * @return string
         *   The label.
         */
        public function label(): string {
          return 'Scale';
        }

        /**
         * Gets the configuration.
         *
         * @return array<string, mixed>
         *   The configuration.
         */
        public function getConfiguration(): array {
          return ['width' => 800];
        }

      },
    ];

    $style = $this->createMockImageStyle('thumbnail', 'Thumbnail', $effects);
    $this->setUpEntityStorage('image_style', [$style]);

    $this->entityTypeManager->method('getDefinitions')
      ->willReturn([]);

    $result = $this->analyzer->analyze();

    $this->assertArrayHasKey('_files', $result);
    $this->assertArrayHasKey('image_styles', $result['_files']);
    $this->assertArrayHasKey('data', $result);
    $this->assertArrayHasKey('image_styles', $result['data']);

    $styles_data = $result['data']['image_styles'];
    $this->assertArrayHasKey('styles', $styles_data);
    $this->assertArrayHasKey('stats', $styles_data);
    $this->assertEquals(1, $styles_data['stats']['total']);
  }

  /**
   * Tests getAuditChecks returns expected structure.
   *
   * @covers ::getAuditChecks
   */
  public function testGetAuditChecks(): void {
    $checks = $this->analyzer->getAuditChecks();

    $expected_keys = [
      'modules',
      'image_styles',
      'responsive_styles',
      'ckeditor_styles',
      'unused_styles',
      'lazy_loading',
      'image_fields',
      'image_fields_issues',
    ];

    foreach ($expected_keys as $key) {
      $this->assertArrayHasKey($key, $checks, "Missing check: $key");
      $this->assertArrayHasKey('label', $checks[$key]);
      $this->assertArrayHasKey('description', $checks[$key]);
      $this->assertArrayHasKey('file_key', $checks[$key]);
      $this->assertArrayHasKey('affects_score', $checks[$key]);
    }

    // Verify scoring checks.
    $this->assertTrue($checks['modules']['affects_score']);
    $this->assertTrue($checks['unused_styles']['affects_score']);
    $this->assertTrue($checks['lazy_loading']['affects_score']);
    $this->assertTrue($checks['image_fields_issues']['affects_score']);

    // Verify informational checks.
    $this->assertFalse($checks['image_styles']['affects_score']);
    $this->assertFalse($checks['responsive_styles']['affects_score']);
    $this->assertFalse($checks['ckeditor_styles']['affects_score']);
    $this->assertFalse($checks['image_fields']['affects_score']);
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
   * Tests buildCheckContent for modules check.
   *
   * @covers ::buildCheckContent
   * @covers ::getModulesContent
   * @covers ::getModuleCategoryConfig
   * @covers ::buildModuleCategoryRow
   */
  public function testBuildCheckContentModules(): void {
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);
    $this->componentBuilder->method('header')
      ->willReturnCallback(fn($label) => ['data' => $label]);
    $this->componentBuilder->method('row')
      ->willReturnCallback(fn($cells) => $cells);
    $this->componentBuilder->method('cell')
      ->willReturnCallback(fn($content) => ['data' => $content]);
    $this->componentBuilder->method('icon')
      ->willReturn('icon');
    $this->componentBuilder->method('badge')
      ->willReturnCallback(fn($label) => $label);
    $this->componentBuilder->method('itemName')
      ->willReturnCallback(fn($label) => $label);

    $data = [
      'data' => [
        'modules' => [
          'essential_installed' => [
            'responsive_image' => [
              'label' => 'Responsive Image',
              'description' => 'Provides responsive images',
            ],
          ],
          'essential_missing' => [],
          'recommended_installed' => [],
          'recommended_missing' => [],
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent('modules', $data);
    $this->assertArrayHasKey('#type', $result);
    $this->assertEquals('table', $result['#type']);
  }

  /**
   * Tests buildCheckContent for image_styles check.
   *
   * @covers ::buildCheckContent
   * @covers ::getImageStylesContent
   * @covers ::buildImageStyleRow
   * @covers ::buildEffectsList
   * @covers ::buildUsageCell
   * @covers ::buildUsageBadge
   */
  public function testBuildCheckContentImageStyles(): void {
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);
    $this->componentBuilder->method('header')
      ->willReturnCallback(fn($label) => ['data' => $label]);
    $this->componentBuilder->method('row')
      ->willReturnCallback(fn($cells) => $cells);
    $this->componentBuilder->method('cell')
      ->willReturnCallback(fn($content) => ['data' => $content]);
    $this->componentBuilder->method('icon')
      ->willReturn('icon');
    $this->componentBuilder->method('badge')
      ->willReturnCallback(fn($label) => $label);

    $data = [
      'data' => [
        'image_styles' => [
          'styles' => [
            'thumbnail' => [
              'id' => 'thumbnail',
              'label' => 'Thumbnail',
              'effects' => [],
              'effects_count' => 0,
            ],
          ],
        ],
        'image_styles_summary' => [
          'thumbnail' => [
            'id' => 'thumbnail',
            'label' => 'Thumbnail',
            'in_displays' => TRUE,
            'in_responsive' => FALSE,
            'in_ckeditor' => FALSE,
            'is_used' => TRUE,
          ],
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent('image_styles', $data);
    $this->assertArrayHasKey('#type', $result);
    $this->assertEquals('table', $result['#type']);
  }

  /**
   * Tests that image style labels are escaped in the styles table cells.
   *
   * @covers ::buildImageStyleRow
   * @covers ::buildEffectsList
   */
  public function testImageStyleRowEscapesSiteLabels(): void {
    $payload = '<img src="https://attacker.example/x.png">';
    $this->componentBuilder->method('cell')
      ->willReturnCallback(fn($content) => ['data' => $content]);
    $this->componentBuilder->method('row')
      ->willReturnCallback(fn($cells) => $cells);
    $this->componentBuilder->method('icon')
      ->willReturn('icon');
    $this->componentBuilder->method('badge')
      ->willReturnCallback(fn($label) => $label);

    $row = $this->invokeProtectedMethod('buildImageStyleRow', [
      [
        'id' => 'thumbnail',
        'label' => $payload,
        'effects' => [['label' => $payload]],
      ],
      NULL,
    ]);

    $this->assertStringContainsString('&lt;img', $row[0]);
    $this->assertStringContainsString('&lt;img', $row[2]);
    $this->assertStringNotContainsString('<img', $row[0] . $row[2]);
  }

  /**
   * Tests buildCheckContent for responsive_styles when module missing.
   *
   * @covers ::buildCheckContent
   * @covers ::getResponsiveStylesContent
   */
  public function testBuildCheckContentResponsiveStylesModuleMissing(): void {
    $this->moduleHandler->method('moduleExists')
      ->with('responsive_image')
      ->willReturn(FALSE);

    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'status_messages']);

    $data = [
      'data' => [
        'responsive_styles' => [
          'styles' => [],
          'stats' => ['total' => 0],
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent('responsive_styles', $data);
    $this->assertArrayHasKey('#type', $result);
    $this->assertEquals('status_messages', $result['#type']);
  }

  /**
   * Tests that the unused image style message is plain text.
   *
   * @covers ::findUnusedImageStyles
   */
  public function testUnusedImageStyleMessageIsPlainText(): void {
    $results = [];
    $image_styles = [
      'styles' => [
        'odd' => ['label' => 'Tom & "Jerry" <b>\'s', 'effects_count' => 1],
      ],
    ];

    $this->invokeProtectedMethod('findUnusedImageStyles', [$image_styles, [], &$results]);

    $this->assertSame(
      'Image style "Tom & "Jerry" <b>\'s" is defined but not used in any display, view, responsive style, CKEditor or other configuration, nor found in text content.',
      // @phpstan-ignore offsetAccess.notFound
      $results[0]['message'],
    );
  }

  /**
   * Tests that the responsive style fallback is escaped once in its cell.
   *
   * @covers ::getResponsiveStylesContent
   */
  public function testResponsiveStyleFallbackEscapedOnce(): void {
    $this->moduleHandler->method('moduleExists')->willReturn(TRUE);
    $this->componentBuilder->method('cell')
      ->willReturnCallback(fn (string $content): array => ['#content' => $content]);
    $this->componentBuilder->method('row')->willReturnArgument(0);
    $this->componentBuilder->method('table')
      ->willReturnCallback(fn (array $headers, array $rows): array => $rows);

    $data = [
      'data' => [
        'responsive_styles' => [
          'styles' => [
            [
              'id' => 'hero',
              'label' => 'Hero',
              'image_styles_count' => 1,
              'mappings' => [],
              'fallback_image_style' => 'a&b<c>',
            ],
          ],
        ],
      ],
    ];

    $rows = $this->invokeProtectedMethod('getResponsiveStylesContent', [$data]);

    $this->assertSame('Fallback: a&amp;b&lt;c&gt;', $rows[0][3]);
  }

  /**
   * Tests analyzeFormatter with responsive image formatter.
   *
   * @covers ::analyzeFormatter
   */
  public function testAnalyzeFormatterResponsive(): void {
    $result = $this->invokeProtectedMethod('analyzeFormatter', [
      'responsive_image',
      ['responsive_image_style' => 'hero'],
    ]);

    $this->assertTrue($result['uses_responsive']);
    $this->assertFalse($result['uses_image_style']);
    $this->assertEquals('hero', $result['responsive_style']);
    $this->assertNull($result['image_style']);
    $this->assertEquals('responsive', $result['status']);
  }

  /**
   * Tests analyzeFormatter with standard image formatter with style.
   *
   * @covers ::analyzeFormatter
   */
  public function testAnalyzeFormatterWithStyle(): void {
    $result = $this->invokeProtectedMethod('analyzeFormatter', [
      'image',
      ['image_style' => 'thumbnail'],
    ]);

    $this->assertFalse($result['uses_responsive']);
    $this->assertTrue($result['uses_image_style']);
    $this->assertEquals('thumbnail', $result['image_style']);
    $this->assertEquals('styled', $result['status']);
  }

  /**
   * Tests analyzeFormatter with standard image formatter without style.
   *
   * @covers ::analyzeFormatter
   */
  public function testAnalyzeFormatterWithoutStyle(): void {
    $result = $this->invokeProtectedMethod('analyzeFormatter', [
      'image',
      ['image_style' => ''],
    ]);

    $this->assertFalse($result['uses_responsive']);
    $this->assertFalse($result['uses_image_style']);
    $this->assertNull($result['image_style']);
    $this->assertEquals('no_style', $result['status']);
  }

  /**
   * Tests analyzeFormatter with other formatter types.
   *
   * @covers ::analyzeFormatter
   */
  public function testAnalyzeFormatterOther(): void {
    $result = $this->invokeProtectedMethod('analyzeFormatter', [
      'media_thumbnail',
      ['image_style' => 'thumbnail'],
    ]);

    $this->assertFalse($result['uses_responsive']);
    $this->assertFalse($result['uses_image_style']);
    $this->assertNull($result['image_style']);
    $this->assertNull($result['responsive_style']);
    $this->assertEquals('other_formatter', $result['status']);
  }

  /**
   * Tests analyzeFormatter with lazy loading enabled.
   *
   * @covers ::analyzeFormatter
   */
  public function testAnalyzeFormatterWithLazyLoading(): void {
    $result = $this->invokeProtectedMethod('analyzeFormatter', [
      'image',
      [
        'image_style' => 'thumbnail',
        'image_loading' => ['attribute' => 'lazy'],
      ],
    ]);

    $this->assertTrue($result['has_lazy_loading']);
    $this->assertEquals('styled', $result['status']);
  }

  /**
   * Tests analyzeFormatter with eager loading.
   *
   * @covers ::analyzeFormatter
   */
  public function testAnalyzeFormatterWithEagerLoading(): void {
    $result = $this->invokeProtectedMethod('analyzeFormatter', [
      'image',
      [
        'image_style' => 'thumbnail',
        'image_loading' => ['attribute' => 'eager'],
      ],
    ]);

    $this->assertFalse($result['has_lazy_loading']);
  }

  /**
   * Tests getSimplifiedBreakpointName with simple breakpoint.
   *
   * @covers ::getSimplifiedBreakpointName
   */
  public function testGetSimplifiedBreakpointNameSimple(): void {
    $result = $this->invokeProtectedMethod('getSimplifiedBreakpointName', [
      'theme_name.mobile',
      '1x',
    ]);

    $this->assertEquals('Mobile', $result);
  }

  /**
   * Tests getSimplifiedBreakpointName with 2x multiplier.
   *
   * @covers ::getSimplifiedBreakpointName
   */
  public function testGetSimplifiedBreakpointNameWithMultiplier(): void {
    $result = $this->invokeProtectedMethod('getSimplifiedBreakpointName', [
      'theme_name.desktop',
      '2x',
    ]);

    $this->assertEquals('Desktop (2x)', $result);
  }

  /**
   * Tests getSimplifiedBreakpointName with underscores and dashes.
   *
   * @covers ::getSimplifiedBreakpointName
   */
  public function testGetSimplifiedBreakpointNameWithUnderscores(): void {
    $result = $this->invokeProtectedMethod('getSimplifiedBreakpointName', [
      'theme_name.tablet_landscape',
      '1x',
    ]);

    $this->assertEquals('Tablet landscape', $result);
  }

  /**
   * Tests calculateScores with all factors optimal.
   *
   * @covers ::calculateScores
   * @covers ::calculateModulesFactor
   * @covers ::calculateImageFieldsFactor
   * @covers ::calculateUnusedStylesFactor
   * @covers ::calculateLazyLoadingFactor
   * @covers ::buildImageFieldsDescription
   * @covers ::buildLazyLoadingDescription
   */
  public function testCalculateScoresOptimal(): void {
    $modules_analysis = [
      'stats' => [
        'essential_installed' => 1,
        'essential_missing' => 0,
        'missing_count' => 0,
      ],
    ];

    $image_fields = [
      'stats' => [
        'fields_with_responsive' => 5,
        'fields_with_image_style' => 0,
        'fields_without_style' => 0,
      ],
    ];

    $unused_styles = [
      'stats' => [
        'unused_image_styles' => 0,
        'unused_responsive_styles' => 0,
        'total_unused' => 0,
      ],
    ];

    $lazy_loading = [
      'stats' => [
        'with_lazy_loading' => 5,
        'without_lazy_loading' => 0,
        'total' => 5,
        'percentage' => 100,
      ],
    ];

    $result = $this->invokeProtectedMethod('calculateScores', [
      $modules_analysis,
      $image_fields,
      $unused_styles,
      $lazy_loading,
    ]);

    $this->assertArrayHasKey('factors', $result);
    $factors = $result['factors'];

    $this->assertEquals(100, $factors['modules']['score']);
    $this->assertEquals(100, $factors['image_fields']['score']);
    $this->assertEquals(100, $factors['unused_styles']['score']);
    $this->assertEquals(100, $factors['lazy_loading']['score']);
  }

  /**
   * Tests calculateScores with missing essential modules.
   *
   * @covers ::calculateScores
   * @covers ::calculateModulesFactor
   * @covers ::calculateImageFieldsFactor
   * @covers ::calculateUnusedStylesFactor
   * @covers ::calculateLazyLoadingFactor
   * @covers ::buildImageFieldsDescription
   * @covers ::buildLazyLoadingDescription
   */
  public function testCalculateScoresMissingModules(): void {
    $modules_analysis = [
      'stats' => [
        'essential_installed' => 0,
        'essential_missing' => 1,
        'missing_count' => 1,
      ],
    ];

    $image_fields = [
      'stats' => [
        'fields_with_responsive' => 0,
        'fields_with_image_style' => 0,
        'fields_without_style' => 0,
      ],
    ];

    $unused_styles = [
      'stats' => [
        'unused_image_styles' => 0,
        'unused_responsive_styles' => 0,
        'total_unused' => 0,
      ],
    ];

    $lazy_loading = [
      'stats' => [
        'with_lazy_loading' => 0,
        'without_lazy_loading' => 0,
        'total' => 0,
        'percentage' => 0,
      ],
    ];

    $result = $this->invokeProtectedMethod('calculateScores', [
      $modules_analysis,
      $image_fields,
      $unused_styles,
      $lazy_loading,
    ]);

    $this->assertEquals(0, $result['factors']['modules']['score']);
  }

  /**
   * Tests calculateScores with image field issues.
   *
   * @covers ::calculateScores
   * @covers ::calculateModulesFactor
   * @covers ::calculateImageFieldsFactor
   * @covers ::calculateUnusedStylesFactor
   * @covers ::calculateLazyLoadingFactor
   * @covers ::buildImageFieldsDescription
   * @covers ::buildLazyLoadingDescription
   */
  public function testCalculateScoresWithImageFieldIssues(): void {
    $modules_analysis = [
      'stats' => [
        'missing_count' => 0,
      ],
    ];

    // 2 errors (no style), 3 warnings (non-responsive style)
    $image_fields = [
      'stats' => [
        'fields_with_responsive' => 5,
        'fields_with_image_style' => 3,
        'fields_without_style' => 2,
      ],
    ];

    $unused_styles = [
      'stats' => [
        'total_unused' => 0,
      ],
    ];

    $lazy_loading = [
      'stats' => [
        'percentage' => 50,
      ],
    ];

    $result = $this->invokeProtectedMethod('calculateScores', [
      $modules_analysis,
      $image_fields,
      $unused_styles,
      $lazy_loading,
    ]);

    // Score = 100 - (2*20) - (3*10) = 100 - 40 - 30 = 30.
    $this->assertEquals(30, $result['factors']['image_fields']['score']);
  }

  /**
   * Tests calculateScores with unused styles.
   *
   * @covers ::calculateScores
   * @covers ::calculateModulesFactor
   * @covers ::calculateImageFieldsFactor
   * @covers ::calculateUnusedStylesFactor
   * @covers ::calculateLazyLoadingFactor
   * @covers ::buildImageFieldsDescription
   * @covers ::buildLazyLoadingDescription
   */
  public function testCalculateScoresWithUnusedStyles(): void {
    $modules_analysis = [
      'stats' => [
        'missing_count' => 0,
      ],
    ];

    $image_fields = [
      'stats' => [
        'fields_with_responsive' => 10,
        'fields_with_image_style' => 0,
        'fields_without_style' => 0,
      ],
    ];

    // 4 unused styles
    $unused_styles = [
      'stats' => [
        'unused_image_styles' => 3,
        'unused_responsive_styles' => 1,
        'total_unused' => 4,
      ],
    ];

    $lazy_loading = [
      'stats' => [
        'percentage' => 100,
      ],
    ];

    $result = $this->invokeProtectedMethod('calculateScores', [
      $modules_analysis,
      $image_fields,
      $unused_styles,
      $lazy_loading,
    ]);

    // Score = 100 - (4*5) = 80.
    $this->assertEquals(80, $result['factors']['unused_styles']['score']);
  }

  /**
   * Tests that every score factor carries an explicit, equal weight.
   *
   * The factors used to have no 'weight' key, so the score calculation
   * defaulted each one to 1. The explicit weights must keep that weighting,
   * and the checks must declare the same weight as their score factor.
   *
   * @covers ::calculateScores
   * @covers ::getAuditChecks
   */
  public function testScoreFactorsHaveExplicitWeights(): void {
    $result = $this->invokeProtectedMethod('calculateScores', [
      ['stats' => ['missing_count' => 1]],
      [
        'stats' => [
          'fields_with_responsive' => 5,
          'fields_with_image_style' => 3,
          'fields_without_style' => 2,
        ],
      ],
      ['stats' => ['unused_image_styles' => 3, 'unused_responsive_styles' => 1]],
      ['stats' => ['percentage' => 33, 'with_lazy_loading' => 1, 'total' => 3]],
    ]);
    $factors = $result['factors'];

    foreach ($factors as $factor_id => $factor) {
      $this->assertArrayHasKey('weight', $factor, "Factor $factor_id has no weight.");
      $this->assertSame(25, $factor['weight'], "Factor $factor_id weight.");
    }

    // The total is unchanged from the implicit weighting (each factor 1):
    // round((0 + 30 + 80 + 33) / 4) = 36.
    $runner = (new \ReflectionClass(AuditRunner::class))->newInstanceWithoutConstructor();
    $calculate = new \ReflectionMethod(AuditRunner::class, 'calculateWeightedScore');
    $unweighted = array_map(static function (array $factor): array {
      unset($factor['weight']);
      return $factor;
    }, $factors);
    $this->assertSame(36, $calculate->invoke($runner, $unweighted));
    $this->assertSame(36, $calculate->invoke($runner, $factors));

    // Each scoring check declares the weight of its score factor.
    foreach ($this->analyzer->getAuditChecks() as $check_id => $check) {
      if (!$check['affects_score']) {
        continue;
      }
      $factor_key = $check['score_factor_key'] ?? $check_id;
      $this->assertArrayHasKey('weight', $check, "Check $check_id has no weight.");
      $this->assertSame($factors[$factor_key]['weight'], $check['weight']);
    }
  }

  /**
   * Tests analyzeModules with all modules installed.
   *
   * @covers ::analyzeModules
   */
  public function testAnalyzeModulesAllInstalled(): void {
    $this->moduleHandler->method('moduleExists')
      ->willReturnCallback(function (string $module): bool {
        return in_array($module, ['responsive_image', 'imageapi_optimize', 'webp'], TRUE);
      });

    $result = $this->invokeProtectedMethod('analyzeModules', []);

    $this->assertEmpty($result['results']);
    $this->assertArrayHasKey('essential_installed', $result);
    $this->assertArrayHasKey('recommended_installed', $result);
    $this->assertEquals(1, $result['stats']['essential_installed']);
    $this->assertEquals(2, $result['stats']['recommended_installed']);
    $this->assertEquals(0, $result['stats']['essential_missing']);
  }

  /**
   * Tests analyzeModules with missing modules.
   *
   * @covers ::analyzeModules
   */
  public function testAnalyzeModulesMissing(): void {
    $this->moduleHandler->method('moduleExists')
      ->willReturn(FALSE);

    $result = $this->invokeProtectedMethod('analyzeModules', []);

    $this->assertNotEmpty($result['results']);
    $this->assertEquals(1, $result['stats']['essential_missing']);
    $this->assertEquals(2, $result['stats']['recommended_missing']);

    // Check for error result about missing essential module.
    $error_found = FALSE;
    foreach ($result['results'] as $item) {
      if ($item['code'] === 'MISSING_ESSENTIAL_MODULE') {
        $error_found = TRUE;
        $this->assertEquals('error', $item['severity']);
        break;
      }
    }
    $this->assertTrue($error_found);
  }

  /**
   * Tests missing modules declared not needed are acknowledged.
   *
   * @covers ::analyzeModules
   * @covers ::calculateModulesFactor
   */
  public function testAnalyzeModulesNotNeeded(): void {
    $this->setUpConfig("responsive_image\nwebp");
    $this->moduleHandler->method('moduleExists')->willReturn(FALSE);

    $result = $this->invokeProtectedMethod('analyzeModules', []);

    $this->assertSame(0, $result['stats']['essential_missing']);
    $this->assertSame(1, $result['stats']['recommended_missing']);
    $by_module = [];
    foreach ($result['results'] as $item) {
      $by_module[$item['details']['module']] = $item;
    }
    foreach (['responsive_image', 'webp'] as $module) {
      $this->assertSame('info', $by_module[$module]['severity']);
      $this->assertTrue($by_module[$module]['details']['acknowledged']);
    }
    $this->assertSame('notice', $by_module['imageapi_optimize']['severity']);

    $factor = $this->invokeProtectedMethod('calculateModulesFactor', [$result]);
    $this->assertSame(100, $factor['score']);
  }

  /**
   * Tests that modules not listed keep their severity and score.
   *
   * @covers ::analyzeModules
   * @covers ::calculateModulesFactor
   */
  public function testAnalyzeModulesNotListedKeepSeverity(): void {
    $this->setUpConfig('some_other_module');
    $this->moduleHandler->method('moduleExists')->willReturn(FALSE);

    $result = $this->invokeProtectedMethod('analyzeModules', []);

    $this->assertSame(1, $result['stats']['essential_missing']);
    $this->assertSame(2, $result['stats']['recommended_missing']);
    $severities = array_column($result['results'], 'severity', 'code');
    $this->assertSame('error', $severities['MISSING_ESSENTIAL_MODULE']);
    $this->assertSame('notice', $severities['MISSING_RECOMMENDED_MODULE']);

    $factor = $this->invokeProtectedMethod('calculateModulesFactor', [$result]);
    $this->assertSame(0, $factor['score']);
  }

  /**
   * Tests analyzeResponsiveStyles when module not installed.
   *
   * @covers ::analyzeResponsiveStyles
   */
  public function testAnalyzeResponsiveStylesModuleNotInstalled(): void {
    $this->moduleHandler->method('moduleExists')
      ->with('responsive_image')
      ->willReturn(FALSE);

    $result = $this->invokeProtectedMethod('analyzeResponsiveStyles', []);

    $this->assertEmpty($result['styles']);
    $this->assertTrue($result['stats']['module_missing']);
    $this->assertEquals(0, $result['stats']['total']);
  }

  /**
   * Tests analyzeResponsiveStyles with responsive styles.
   *
   * @covers ::analyzeResponsiveStyles
   * @covers ::buildResponsiveStyleData
   * @covers ::processResponsiveMapping
   * @covers ::getSimplifiedBreakpointName
   * @covers ::processImageStyleMapping
   * @covers ::processSizesMapping
   */
  public function testAnalyzeResponsiveStyles(): void {
    $this->moduleHandler->method('moduleExists')
      ->with('responsive_image')
      ->willReturn(TRUE);

    $mapping = [
      'breakpoint_id' => 'theme.desktop',
      'multiplier' => '1x',
      'image_mapping_type' => 'image_style',
      'image_mapping' => 'thumbnail',
    ];

    $style = $this->createMockResponsiveStyle('hero', 'Hero', [$mapping], 'fallback');
    $this->setUpEntityStorage('responsive_image_style', [$style]);

    $result = $this->invokeProtectedMethod('analyzeResponsiveStyles', []);

    $this->assertArrayHasKey('hero', $result['styles']);
    $hero = $result['styles']['hero'];
    $this->assertEquals('Hero', $hero['label']);
    $this->assertEquals('fallback', $hero['fallback_image_style']);
    $this->assertContains('thumbnail', $hero['image_styles_used']);
  }

  /**
   * Tests analyzeUnusedStyles with unused image styles.
   *
   * @covers ::analyzeUnusedStyles
   * @covers ::collectUsedImageStyles
   * @covers ::findUnusedImageStyles
   * @covers ::findUnusedResponsiveStyles
   */
  public function testAnalyzeUnusedStyles(): void {
    $image_styles = [
      'styles' => [
        'used_style' => ['label' => 'Used Style', 'effects_count' => 1],
        'unused_style' => ['label' => 'Unused Style', 'effects_count' => 2],
      ],
    ];

    $responsive_styles = [
      'styles' => [],
    ];

    $image_fields = [
      'used_image_styles' => ['used_style'],
      'used_responsive_styles' => [],
    ];

    $ckeditor_styles = [
      'used_image_styles' => [],
    ];

    $result = $this->invokeProtectedMethod('analyzeUnusedStyles', [
      $image_styles,
      $responsive_styles,
      $image_fields,
      $ckeditor_styles,
    ]);

    $this->assertArrayHasKey('unused_style', $result['unused_image_styles']);
    $this->assertArrayNotHasKey('used_style', $result['unused_image_styles']);
    $this->assertEquals(1, $result['stats']['unused_image_styles']);
    $this->assertNotEmpty($result['results']);
  }

  /**
   * Tests analyzeLazyLoading.
   *
   * @covers ::analyzeLazyLoading
   */
  public function testAnalyzeLazyLoading(): void {
    $image_fields = [
      'stats' => [
        'fields_with_lazy_loading' => 7,
        'fields_without_lazy_loading' => 3,
      ],
    ];

    $result = $this->invokeProtectedMethod('analyzeLazyLoading', [$image_fields]);

    $this->assertEquals(7, $result['stats']['with_lazy_loading']);
    $this->assertEquals(3, $result['stats']['without_lazy_loading']);
    $this->assertEquals(10, $result['stats']['total']);
    $this->assertEquals(70.0, $result['stats']['percentage']);
  }

  /**
   * Tests analyzeLazyLoading with no fields.
   *
   * @covers ::analyzeLazyLoading
   */
  public function testAnalyzeLazyLoadingNoFields(): void {
    $image_fields = [
      'stats' => [
        'fields_with_lazy_loading' => 0,
        'fields_without_lazy_loading' => 0,
      ],
    ];

    $result = $this->invokeProtectedMethod('analyzeLazyLoading', [$image_fields]);

    $this->assertEquals(0, $result['stats']['total']);
    $this->assertEquals(0, $result['stats']['percentage']);
  }

  /**
   * Tests analyzeCkeditorStyles when modules not installed.
   *
   * @covers ::analyzeCkeditorStyles
   */
  public function testAnalyzeCkeditorStylesModulesNotInstalled(): void {
    $this->moduleHandler->method('moduleExists')
      ->willReturnCallback(function (string $module): bool {
        return FALSE;
      });

    $image_styles = ['styles' => []];

    $result = $this->invokeProtectedMethod('analyzeCkeditorStyles', [$image_styles]);

    $this->assertEmpty($result['entries']);
    $this->assertFalse($result['stats']['has_ckeditor']);
    $this->assertFalse($result['stats']['has_media']);
  }

  /**
   * Tests analyzeImageStyles with multiple styles.
   *
   * @covers ::analyzeImageStyles
   */
  public function testAnalyzeImageStyles(): void {
    $effects = [
      new class {

        /**
         * Gets the plugin ID.
         *
         * @return string
         *   The plugin ID.
         */
        public function getPluginId(): string {
          return 'image_scale_and_crop';
        }

        /**
         * Gets the label.
         *
         * @return string
         *   The label.
         */
        public function label(): string {
          return 'Scale and crop';
        }

        /**
         * Gets the configuration.
         *
         * @return array<string, mixed>
         *   The configuration.
         */
        public function getConfiguration(): array {
          return ['width' => 800, 'height' => 600];
        }

      },
    ];

    $style1 = $this->createMockImageStyle('thumbnail', 'Thumbnail', $effects);
    $style2 = $this->createMockImageStyle('large', 'Large', []);

    $this->setUpEntityStorage('image_style', [$style1, $style2]);

    $result = $this->invokeProtectedMethod('analyzeImageStyles', []);

    $this->assertEquals(2, $result['stats']['total']);
    $this->assertArrayHasKey('thumbnail', $result['styles']);
    $this->assertArrayHasKey('large', $result['styles']);
    $this->assertEquals(1, $result['styles']['thumbnail']['effects_count']);
    $this->assertEquals(0, $result['styles']['large']['effects_count']);
  }

  /**
   * Tests countBySeverity method.
   *
   * @covers ::countBySeverity
   */
  public function testCountBySeverity(): void {
    $results = [
      ['severity' => 'error', 'message' => 'Error 1'],
      ['severity' => 'error', 'message' => 'Error 2'],
      ['severity' => 'warning', 'message' => 'Warning 1'],
      ['severity' => 'warning', 'message' => 'Warning 2'],
      ['severity' => 'warning', 'message' => 'Warning 3'],
      ['severity' => 'notice', 'message' => 'Notice 1'],
    ];

    $error_count = $this->invokeProtectedMethod('countBySeverity', [$results, 'error']);
    $warning_count = $this->invokeProtectedMethod('countBySeverity', [$results, 'warning']);
    $notice_count = $this->invokeProtectedMethod('countBySeverity', [$results, 'notice']);
    $ok_count = $this->invokeProtectedMethod('countBySeverity', [$results, 'ok']);

    $this->assertEquals(2, $error_count);
    $this->assertEquals(3, $warning_count);
    $this->assertEquals(1, $notice_count);
    $this->assertEquals(0, $ok_count);
  }

  /**
   * Tests buildModulesFile method.
   *
   * @covers ::buildModulesFile
   * @covers ::countBySeverity
   */
  public function testBuildModulesFile(): void {
    $modules_analysis = [
      'results' => [
        ['severity' => 'error', 'code' => 'MISSING_ESSENTIAL_MODULE', 'message' => 'Test error'],
        ['severity' => 'warning', 'code' => 'TEST_WARNING', 'message' => 'Test warning'],
        ['severity' => 'notice', 'code' => 'TEST_NOTICE', 'message' => 'Test notice'],
      ],
    ];

    $result = $this->invokeProtectedMethod('buildModulesFile', [$modules_analysis]);

    $this->assertArrayHasKey('results', $result);
    $this->assertArrayHasKey('summary', $result);
    $this->assertEquals(1, $result['summary']['errors']);
    $this->assertEquals(1, $result['summary']['warnings']);
    $this->assertEquals(1, $result['summary']['notices']);
  }

  /**
   * Tests buildImageStylesFile method.
   *
   * @covers ::buildImageStylesFile
   */
  public function testBuildImageStylesFile(): void {
    $image_styles = [
      'styles' => [
        'thumbnail' => ['label' => 'Thumbnail'],
      ],
    ];

    $result = $this->invokeProtectedMethod('buildImageStylesFile', [$image_styles]);

    $this->assertArrayHasKey('results', $result);
    $this->assertArrayHasKey('summary', $result);
    $this->assertEquals(0, $result['summary']['errors']);
    $this->assertEquals(0, $result['summary']['warnings']);
    $this->assertEquals(0, $result['summary']['notices']);
  }

  /**
   * Tests buildResponsiveStylesFile method.
   *
   * @covers ::buildResponsiveStylesFile
   */
  public function testBuildResponsiveStylesFile(): void {
    $responsive_styles = [
      'styles' => [
        'hero' => ['label' => 'Hero'],
      ],
    ];

    $result = $this->invokeProtectedMethod('buildResponsiveStylesFile', [$responsive_styles]);

    $this->assertArrayHasKey('results', $result);
    $this->assertEquals(0, $result['summary']['errors']);
    $this->assertEquals(0, $result['summary']['warnings']);
    $this->assertEquals(0, $result['summary']['notices']);
  }

  /**
   * Tests buildCkeditorStylesFile method.
   *
   * @covers ::buildCkeditorStylesFile
   */
  public function testBuildCkeditorStylesFile(): void {
    $ckeditor_styles = [
      'entries' => [],
      'used_image_styles' => [],
    ];

    $result = $this->invokeProtectedMethod('buildCkeditorStylesFile', [$ckeditor_styles]);

    $this->assertArrayHasKey('results', $result);
    $this->assertEquals(0, $result['summary']['errors']);
    $this->assertEquals(0, $result['summary']['warnings']);
    $this->assertEquals(0, $result['summary']['notices']);
  }

  /**
   * Tests buildUnusedStylesFile method.
   *
   * @covers ::buildUnusedStylesFile
   * @covers ::countBySeverity
   */
  public function testBuildUnusedStylesFile(): void {
    $unused_styles = [
      'results' => [
        ['severity' => 'notice', 'code' => 'UNUSED_IMAGE_STYLE', 'message' => 'Unused style'],
        ['severity' => 'notice', 'code' => 'UNUSED_RESPONSIVE_STYLE', 'message' => 'Unused responsive'],
      ],
    ];

    $result = $this->invokeProtectedMethod('buildUnusedStylesFile', [$unused_styles]);

    $this->assertArrayHasKey('results', $result);
    $this->assertEquals(0, $result['summary']['errors']);
    $this->assertEquals(0, $result['summary']['warnings']);
    $this->assertEquals(2, $result['summary']['notices']);
  }

  /**
   * Tests buildLazyLoadingFile method.
   *
   * @covers ::buildLazyLoadingFile
   */
  public function testBuildLazyLoadingFile(): void {
    $lazy_loading = [
      'stats' => [
        'with_lazy_loading' => 5,
        'without_lazy_loading' => 3,
      ],
    ];

    $result = $this->invokeProtectedMethod('buildLazyLoadingFile', [$lazy_loading]);

    $this->assertArrayHasKey('results', $result);
    $this->assertEquals(0, $result['summary']['errors']);
    $this->assertEquals(0, $result['summary']['warnings']);
    $this->assertEquals(0, $result['summary']['notices']);
  }

  /**
   * Tests buildImageFieldsFile method.
   *
   * @covers ::buildImageFieldsFile
   * @covers ::countBySeverity
   */
  public function testBuildImageFieldsFile(): void {
    $image_fields = [
      'results' => [
        ['severity' => 'error', 'code' => 'IMAGE_WITHOUT_STYLE', 'message' => 'No style'],
        ['severity' => 'warning', 'code' => 'IMAGE_NOT_RESPONSIVE', 'message' => 'Not responsive'],
      ],
    ];

    $result = $this->invokeProtectedMethod('buildImageFieldsFile', [$image_fields]);

    $this->assertArrayHasKey('results', $result);
    $this->assertArrayHasKey('summary', $result);
    $this->assertEquals(1, $result['summary']['errors']);
    $this->assertEquals(1, $result['summary']['warnings']);
  }

  /**
   * Tests buildImageFieldsIssuesFile method.
   *
   * @covers ::buildImageFieldsIssuesFile
   * @covers ::countBySeverity
   */
  public function testBuildImageFieldsIssuesFile(): void {
    $image_fields = [
      'results' => [
        ['severity' => 'error', 'code' => 'IMAGE_WITHOUT_STYLE', 'message' => 'No style'],
        ['severity' => 'warning', 'code' => 'IMAGE_NOT_RESPONSIVE', 'message' => 'Not responsive'],
        ['severity' => 'ok', 'code' => 'OK', 'message' => 'All good'],
      ],
    ];

    $result = $this->invokeProtectedMethod('buildImageFieldsIssuesFile', [$image_fields]);

    $this->assertArrayHasKey('results', $result);
    $this->assertArrayHasKey('summary', $result);
    $this->assertEquals(1, $result['summary']['errors']);
    $this->assertEquals(1, $result['summary']['warnings']);
  }

  /**
   * Tests buildImageStylesSummary method.
   *
   * @covers ::buildImageStylesSummary
   * @covers ::collectStyleUsageContext
   * @covers ::collectResponsiveStyleUsage
   * @covers ::buildStyleSummaryEntry
   */
  public function testBuildImageStylesSummary(): void {
    $image_styles = [
      'styles' => [
        'style1' => ['label' => 'Style 1', 'effects_count' => 2],
        'style2' => ['label' => 'Style 2', 'effects_count' => 1],
      ],
    ];

    $image_fields = [
      'used_image_styles' => ['style1'],
    ];

    $responsive_styles = [
      'styles' => [],
    ];

    $ckeditor_styles = [
      'used_image_styles' => [],
    ];

    $this->moduleHandler->method('moduleExists')
      ->with('responsive_image')
      ->willReturn(TRUE);

    $result = $this->invokeProtectedMethod('buildImageStylesSummary', [
      $image_styles,
      $image_fields,
      $responsive_styles,
      $ckeditor_styles,
    ]);

    $this->assertArrayHasKey('style1', $result);
    $this->assertArrayHasKey('style2', $result);
    $this->assertTrue($result['style1']['in_displays']);
    $this->assertFalse($result['style2']['in_displays']);
    $this->assertTrue($result['style1']['is_used']);
    $this->assertFalse($result['style2']['is_used']);
  }

  /**
   * Tests getContentEntityTypes method.
   *
   * @covers ::getContentEntityTypes
   */
  public function testGetContentEntityTypes(): void {
    $entity_type1 = $this->createMock(EntityTypeInterface::class);
    $entity_type1->method('getGroup')->willReturn('content');
    $entity_type1->method('get')->with('field_ui_base_route')->willReturn('entity.node.field_ui_fields');

    $entity_type2 = $this->createMock(EntityTypeInterface::class);
    $entity_type2->method('getGroup')->willReturn('configuration');

    $entity_type3 = $this->createMock(EntityTypeInterface::class);
    $entity_type3->method('getGroup')->willReturn('content');
    $entity_type3->method('get')->with('field_ui_base_route')->willReturn(NULL);

    $this->entityTypeManager->method('getDefinitions')
      ->willReturn([
        'node' => $entity_type1,
        'user' => $entity_type3,
        'block' => $entity_type2,
      ]);

    $result = $this->invokeProtectedMethod('getContentEntityTypes', []);

    $this->assertIsArray($result);
    $this->assertContains('node', $result);
    $this->assertNotContains('block', $result);
  }

  /**
   * Tests analyzeImageFields method.
   *
   * @covers ::analyzeImageFields
   * @covers ::getContentEntityTypes
   * @covers ::analyzeEntityTypeImageFields
   * @covers ::getImageFieldsForBundle
   * @covers ::analyzeBundleViewModes
   */
  public function testAnalyzeImageFieldsEmpty(): void {
    // With no entity types, analyzeImageFields returns empty structure.
    $this->entityTypeManager->method('getDefinitions')
      ->willReturn([]);

    $result = $this->invokeProtectedMethod('analyzeImageFields', []);

    $this->assertArrayHasKey('results', $result);
    $this->assertArrayHasKey('fields', $result);
    $this->assertArrayHasKey('stats', $result);
    $this->assertArrayHasKey('used_image_styles', $result);
    $this->assertArrayHasKey('used_responsive_styles', $result);
  }

  /**
   * Tests processFieldComponent method.
   *
   * @covers ::processFieldComponent
   * @covers ::analyzeFormatter
   * @covers ::buildFieldResultDetails
   * @covers ::trackUsedStyles
   * @covers ::updateLazyLoadingStats
   * @covers ::ensureFieldsDataStructure
   * @covers ::updateSeverityCounters
   * @covers ::determineSeverity
   * @covers ::buildCounterSuffix
   */
  public function testProcessFieldComponent(): void {
    $context = [
      'entity_type_id' => 'node',
      'entity_type_label' => 'Content',
      'bundle_id' => 'article',
      'bundle_label' => 'Article',
    ];

    $field_info = ['label' => 'Image'];

    $component = [
      'type' => 'responsive_image',
      'settings' => [
        'responsive_image_style' => 'hero',
        'image_loading' => ['attribute' => 'lazy'],
      ],
    ];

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

    $this->invokeProtectedMethod('processFieldComponent', [
      $context,
      'field_image',
      $field_info,
      'default',
      'Default',
      $component,
      &$results,
      &$fields_data,
      &$stats,
      &$used_image_styles,
      &$used_responsive_styles,
    ]);

    $this->assertNotEmpty($fields_data);
    $this->assertEquals('node', array_key_first($fields_data));
    // @phpstan-ignore offsetAccess.notFound
    $this->assertNotEmpty($fields_data['node']['bundles']);
    // @phpstan-ignore offsetAccess.notFound
    $this->assertEquals('article', array_key_first($fields_data['node']['bundles']));

    // Check stats were updated.
    $this->assertGreaterThanOrEqual(0, $stats['fields_with_lazy_loading'] + $stats['fields_without_lazy_loading']);
  }

  /**
   * Tests buildUsageCell method.
   *
   * @covers ::buildUsageCell
   */
  public function testBuildUsageCell(): void {
    $this->componentBuilder->method('cell')
      ->willReturnCallback(function ($content, array $options = []) {
        return ['content' => $content, 'options' => $options];
      });
    $this->componentBuilder->method('badge')
      ->willReturnCallback(function ($label) {
        return "badge:$label";
      });
    $this->componentBuilder->method('icon')
      ->willReturn('icon');

    // Test TRUE (used).
    $result = $this->invokeProtectedMethod('buildUsageCell', [TRUE]);
    $this->assertArrayHasKey('content', $result);

    // Test FALSE (not used).
    $result = $this->invokeProtectedMethod('buildUsageCell', [FALSE]);
    $this->assertArrayHasKey('content', $result);

    // Test NULL (not applicable).
    $result = $this->invokeProtectedMethod('buildUsageCell', [NULL]);
    $this->assertArrayHasKey('content', $result);
  }

  /**
   * Tests getIssueDescription method.
   *
   * @covers ::getIssueDescription
   */
  public function testGetIssueDescription(): void {
    $result1 = $this->invokeProtectedMethod('getIssueDescription', ['IMAGE_WITHOUT_STYLE']);
    $this->assertIsString($result1);
    $this->assertNotEmpty($result1);

    $result2 = $this->invokeProtectedMethod('getIssueDescription', ['IMAGE_NOT_RESPONSIVE']);
    $this->assertIsString($result2);
    $this->assertNotEmpty($result2);

    $result3 = $this->invokeProtectedMethod('getIssueDescription', ['UNKNOWN_CODE']);
    $this->assertIsString($result3);
    $this->assertEquals('', $result3);
  }

  /**
   * Tests determineSeverity method.
   *
   * @covers ::determineSeverity
   */
  public function testDetermineSeverity(): void {
    $result1 = $this->invokeProtectedMethod('determineSeverity', [2, 3]);
    $this->assertEquals('error', $result1);

    $result2 = $this->invokeProtectedMethod('determineSeverity', [0, 3]);
    $this->assertEquals('warning', $result2);

    $result3 = $this->invokeProtectedMethod('determineSeverity', [0, 0]);
    $this->assertNull($result3);
  }

  /**
   * Tests buildCounterSuffix method.
   *
   * @covers ::buildCounterSuffix
   */
  public function testBuildCounterSuffix(): void {
    $result1 = $this->invokeProtectedMethod('buildCounterSuffix', [2, 3]);
    $this->assertStringContainsString('2', $result1);
    $this->assertStringContainsString('3', $result1);

    $result2 = $this->invokeProtectedMethod('buildCounterSuffix', [0, 3]);
    $this->assertStringContainsString('3', $result2);
    $this->assertStringNotContainsString('0', $result2);

    $result3 = $this->invokeProtectedMethod('buildCounterSuffix', [0, 0]);
    $this->assertEquals('', $result3);
  }

  /**
   * Tests collectCkeditorViewModes method.
   *
   * @covers ::collectCkeditorViewModes
   */
  public function testCollectCkeditorViewModes(): void {
    $filter_format = $this->createMockFilterFormat('basic_html', 'Basic HTML', [
      'media_embed' => [
        'settings' => [
          'allowed_view_modes' => ['default', 'teaser'],
        ],
      ],
    ]);

    $storage = $this->createMock(EntityStorageInterface::class);
    $storage->method('loadMultiple')
      ->willReturn(['basic_html' => $filter_format]);

    $this->entityTypeManager->method('getStorage')
      ->with('filter_format')
      ->willReturn($storage);

    $result = $this->invokeProtectedMethod('collectCkeditorViewModes', []);

    $this->assertIsArray($result);
    // Should contain view modes from the filter format.
    $this->assertArrayHasKey('default', $result);
    $this->assertArrayHasKey('teaser', $result);
  }

  /**
   * Tests extractImageStyleIds method.
   *
   * @covers ::extractImageStyleIds
   * @covers ::isStyleKey
   * @covers ::extractStyleIdsFromValue
   * @covers ::isValidStyleId
   */
  public function testExtractImageStyleIds(): void {
    // Test with direct image_style key.
    $result1 = $this->invokeProtectedMethod('extractImageStyleIds', [
      ['image_style' => 'thumbnail'],
    ]);
    $this->assertContains('thumbnail', $result1);

    // Test with empty settings.
    $result2 = $this->invokeProtectedMethod('extractImageStyleIds', [[]]);
    $this->assertIsArray($result2);
    $this->assertEmpty($result2);

    // Test with style in array value.
    $result3 = $this->invokeProtectedMethod('extractImageStyleIds', [
      ['preview_style' => 'thumbnail'],
    ]);
    $this->assertContains('thumbnail', $result3);
  }

  /**
   * Tests loadViewDisplay method.
   *
   * @covers ::loadViewDisplay
   */
  public function testLoadViewDisplay(): void {
    $display = $this->createMock(EntityViewDisplayInterface::class);
    $display->method('status')->willReturn(TRUE);

    $storage = $this->createMock(EntityStorageInterface::class);
    $storage->method('load')
      ->with('node.article.default')
      ->willReturn($display);

    $this->entityTypeManager->method('getStorage')
      ->with('entity_view_display')
      ->willReturn($storage);

    $result = $this->invokeProtectedMethod('loadViewDisplay', ['node', 'article', 'default']);

    $this->assertInstanceOf(EntityViewDisplayInterface::class, $result);
  }

  /**
   * Tests loadViewDisplay returns null when display not found.
   *
   * @covers ::loadViewDisplay
   */
  public function testLoadViewDisplayNotFound(): void {
    $storage = $this->createMock(EntityStorageInterface::class);
    $storage->method('load')
      ->willReturn(NULL);

    $this->entityTypeManager->method('getStorage')
      ->with('entity_view_display')
      ->willReturn($storage);

    $result = $this->invokeProtectedMethod('loadViewDisplay', ['node', 'article', 'nonexistent']);

    $this->assertNull($result);
  }

  /**
   * Tests processResponsiveMapping method.
   *
   * @covers ::processResponsiveMapping
   * @covers ::getSimplifiedBreakpointName
   * @covers ::processImageStyleMapping
   * @covers ::processSizesMapping
   */
  public function testProcessResponsiveMapping(): void {
    $mapping = [
      'breakpoint_id' => 'theme.desktop',
      'multiplier' => '1x',
      'image_mapping_type' => 'image_style',
      'image_mapping' => 'thumbnail',
    ];

    $mappings = [];
    $image_styles_used = [];

    $this->invokeProtectedMethod('processResponsiveMapping', [
      $mapping,
      &$mappings,
      &$image_styles_used,
    ]);

    $this->assertNotEmpty($mappings);
    $this->assertContains('thumbnail', $image_styles_used);
    // @phpstan-ignore offsetAccess.notFound
    $this->assertEquals('Desktop', $mappings[0]['breakpoint']);
  }

  /**
   * Tests collectDisplayCkeditorEntries method.
   *
   * @covers ::collectDisplayCkeditorEntries
   * @covers ::extractImageStyleIds
   * @covers ::isStyleKey
   * @covers ::extractStyleIdsFromValue
   * @covers ::isValidStyleId
   */
  public function testCollectDisplayCkeditorEntries(): void {
    $display = $this->createMock(EntityViewDisplayInterface::class);
    $display->method('getComponents')
      ->willReturn([
        'field_image' => [
          'type' => 'image',
          'settings' => ['image_style' => 'thumbnail'],
        ],
      ]);
    $display->method('getTargetBundle')->willReturn('image');

    $formats_info = [
      ['format_id' => 'basic_html', 'format_label' => 'Basic HTML'],
    ];

    $entries = [];
    $used_image_styles = [];

    $this->invokeProtectedMethod('collectDisplayCkeditorEntries', [
      $display,
      'default',
      $formats_info,
      ['thumbnail' => ['label' => 'Thumbnail']],
      &$entries,
      &$used_image_styles,
    ]);

    $this->assertNotEmpty($entries);
    $this->assertContains('thumbnail', $used_image_styles);
  }

  /**
   * Tests getImageFieldsContent method.
   *
   * @covers ::buildCheckContent
   * @covers ::getImageFieldsContent
   * @covers ::determineSeverity
   * @covers ::buildCounterSuffix
   */
  public function testGetImageFieldsContent(): void {
    $this->componentBuilder->method('section')
      ->willReturnCallback(function ($title, $content, array $options = []) {
        return ['#type' => 'details', '#title' => $title, 'content' => $content] + $options;
      });
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);

    $data = [
      'data' => [
        'image_fields' => [
          'fields' => [
            'node' => [
              'label' => 'Content',
              'bundles' => [
                'article' => [
                  'label' => 'Article',
                  'fields' => [
                    [
                      'field_name' => 'field_image',
                      'field_label' => 'Image',
                      'view_mode' => 'default',
                      'view_mode_label' => 'Default',
                      'formatter_type' => 'responsive_image',
                      'status' => 'responsive',
                      'severity' => 'ok',
                      'image_style' => NULL,
                      'responsive_style' => 'hero',
                      'has_lazy_loading' => TRUE,
                    ],
                  ],
                  'errors' => 0,
                  'warnings' => 0,
                ],
              ],
              'errors' => 0,
              'warnings' => 0,
            ],
          ],
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent('image_fields', $data);
    // @phpstan-ignore method.alreadyNarrowedType
    $this->assertNotNull($result);
  }

  /**
   * Tests getImageFieldsIssuesContent method.
   *
   * @covers ::buildCheckContent
   * @covers ::getImageFieldsIssuesContent
   * @covers ::buildImageFieldFilters
   * @covers ::buildImageFieldIssues
   * @covers ::buildImageFieldIssueData
   * @covers ::buildImageFieldIssueTags
   * @covers ::getIssueDescription
   */
  public function testGetImageFieldsIssuesContent(): void {
    // The issues come from the section analyze() builds, so they must be
    // listed instead of the "no issues" message.
    $this->componentBuilder->expects($this->never())->method('message');
    $this->componentBuilder->expects($this->once())
      ->method('issueList')
      ->with($this->countOf(1))
      ->willReturn(['#type' => 'issue_list']);

    $data = [
      '_files' => [
        'image_fields_issues' => [
          'results' => [
            [
              'severity' => 'error',
              'code' => 'IMAGE_WITHOUT_STYLE',
              'message' => 'Test',
              'details' => [
                'entity_type_label' => 'Content',
                'bundle_label' => 'Article',
                'entity_type' => 'node',
                'bundle' => 'article',
                'view_mode' => 'default',
                'field_name' => 'field_image',
              ],
            ],
          ],
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent('image_fields_issues', $data);
    $this->assertSame(['#type' => 'issue_list'], $result);
  }

  /**
   * Tests getUnusedStylesContent method.
   *
   * @covers ::buildCheckContent
   * @covers ::getUnusedStylesContent
   * @covers ::buildUnusedImageStylesSection
   * @covers ::buildUnusedResponsiveStylesSection
   */
  public function testGetUnusedStylesContent(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'status_messages']);

    // Test with unused styles.
    $data = [
      'data' => [
        'unused_styles' => [
          'unused_image_styles' => [
            'unused1' => ['label' => 'Unused 1', 'effects_count' => 1],
          ],
          'unused_responsive_styles' => [],
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent('unused_styles', $data);
    // @phpstan-ignore method.alreadyNarrowedType
    $this->assertNotNull($result);
  }

  /**
   * Tests getLazyLoadingContent method.
   *
   * @covers ::buildCheckContent
   * @covers ::getLazyLoadingContent
   * @covers ::buildLazyLoadingMessage
   * @covers ::buildLazyLoadingTable
   */
  public function testGetLazyLoadingContent(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'status_messages']);
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);
    $this->componentBuilder->method('cell')
      ->willReturnCallback(fn($content) => ['data' => $content]);
    $this->componentBuilder->method('row')
      ->willReturnCallback(fn($cells) => $cells);
    $this->componentBuilder->method('header')
      ->willReturnCallback(fn($label) => ['data' => $label]);

    $data = [
      'stats' => [
        'lazy_loading' => [
          'with_lazy_loading' => 8,
          'without_lazy_loading' => 2,
          'total' => 10,
          'percentage' => 80.0,
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent('lazy_loading', $data);

    $this->assertArrayHasKey('summary', $result);
    $this->assertArrayHasKey('table', $result);
  }

  /**
   * Tests getCkeditorStylesContent method.
   *
   * @covers ::buildCheckContent
   * @covers ::getCkeditorStylesContent
   * @covers ::buildCkeditorMissingModulesMessage
   * @covers ::buildCkeditorStylesTable
   */
  public function testGetCkeditorStylesContent(): void {
    $this->moduleHandler->method('moduleExists')
      ->willReturnCallback(function (string $module): bool {
        return in_array($module, ['ckeditor5', 'media'], TRUE);
      });

    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'status_messages']);
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);
    $this->componentBuilder->method('row')
      ->willReturnCallback(fn($cells) => $cells);
    $this->componentBuilder->method('header')
      ->willReturnCallback(fn($label) => ['data' => $label]);
    $this->componentBuilder->method('itemName')
      ->willReturnCallback(fn($label, $id) => $label);

    $data = [
      'data' => [
        'ckeditor_styles' => [
          'entries' => [
            [
              'image_style_id' => 'thumbnail',
              'image_style_label' => 'Thumbnail',
              'format_id' => 'basic_html',
              'format_label' => 'Basic HTML',
              'view_mode' => 'default',
              'media_bundle' => 'image',
              'field_name' => 'field_image',
              'formatter_type' => 'image',
            ],
          ],
          'stats' => [
            'total_styles_used' => 1,
            'total_formats' => 1,
            'has_ckeditor' => TRUE,
            'has_media' => TRUE,
          ],
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent('ckeditor_styles', $data);
    // @phpstan-ignore method.alreadyNarrowedType
    $this->assertNotNull($result);
  }

  /**
   * Tests collectCkeditorEntries with matching displays.
   *
   * @covers ::collectCkeditorEntries
   * @covers ::collectDisplayCkeditorEntries
   * @covers ::extractImageStyleIds
   * @covers ::isStyleKey
   * @covers ::extractStyleIdsFromValue
   * @covers ::isValidStyleId
   */
  public function testCollectCkeditorEntriesWithDisplays(): void {
    $display = $this->createMock(EntityViewDisplayInterface::class);
    $display->method('getComponents')
      ->willReturn([
        'field_media_image' => [
          'type' => 'image',
          'settings' => ['image_style' => 'large'],
        ],
      ]);
    $display->method('getTargetBundle')->willReturn('image');

    $query = $this->createMock(QueryInterface::class);
    $query->method('condition')->willReturnSelf();
    $query->method('accessCheck')->willReturnSelf();
    $query->method('execute')->willReturn(['media.image.default']);

    $storage = $this->createMock(EntityStorageInterface::class);
    $storage->method('getQuery')->willReturn($query);
    $storage->method('loadMultiple')
      ->willReturn(['media.image.default' => $display]);

    $this->entityTypeManager->method('getStorage')
      ->with('entity_view_display')
      ->willReturn($storage);

    $view_modes_by_format = [
      'default' => [
        [
          'format_id' => 'basic_html',
          'format_label' => 'Basic HTML',
        ],
      ],
    ];

    $all_styles = [
      'large' => ['label' => 'Large (480x480)'],
    ];

    $entries = [];
    $used_image_styles = [];

    $this->invokeProtectedMethod('collectCkeditorEntries', [
      $view_modes_by_format,
      $all_styles,
      &$entries,
      &$used_image_styles,
    ]);

    $this->assertNotEmpty($entries);
    $this->assertContains('large', $used_image_styles);
    // @phpstan-ignore offsetAccess.notFound
    $this->assertEquals('basic_html', $entries[0]['format_id']);
  }

  /**
   * Tests collectCkeditorEntries with no matching displays.
   *
   * @covers ::collectCkeditorEntries
   */
  public function testCollectCkeditorEntriesNoDisplays(): void {
    $query = $this->createMock(QueryInterface::class);
    $query->method('condition')->willReturnSelf();
    $query->method('accessCheck')->willReturnSelf();
    $query->method('execute')->willReturn([]);

    $storage = $this->createMock(EntityStorageInterface::class);
    $storage->method('getQuery')->willReturn($query);

    $this->entityTypeManager->method('getStorage')
      ->with('entity_view_display')
      ->willReturn($storage);

    $view_modes_by_format = [
      'default' => [
        [
          'format_id' => 'full_html',
          'format_label' => 'Full HTML',
        ],
      ],
    ];

    $entries = [];
    $used_image_styles = [];

    $this->invokeProtectedMethod('collectCkeditorEntries', [
      $view_modes_by_format,
      [],
      &$entries,
      &$used_image_styles,
    ]);

    $this->assertEmpty($entries);
    $this->assertEmpty($used_image_styles);
  }

  /**
   * Tests collectCkeditorEntries with empty view modes.
   *
   * @covers ::collectCkeditorEntries
   */
  public function testCollectCkeditorEntriesEmptyViewModes(): void {
    $entries = [];
    $used_image_styles = [];

    $this->invokeProtectedMethod('collectCkeditorEntries', [
      [],
      [],
      &$entries,
      &$used_image_styles,
    ]);

    $this->assertEmpty($entries);
    $this->assertEmpty($used_image_styles);
  }

  /**
   * Tests processSizesMapping with sizes_image_styles array.
   *
   * @covers ::processResponsiveMapping
   * @covers ::processSizesMapping
   * @covers ::getSimplifiedBreakpointName
   */
  public function testProcessSizesMapping(): void {
    $this->moduleHandler->method('moduleExists')
      ->with('responsive_image')
      ->willReturn(TRUE);

    $mapping = [
      'breakpoint_id' => 'theme.mobile',
      'multiplier' => '2x',
      'image_mapping_type' => 'sizes',
      'image_mapping' => [
        'sizes_image_styles' => ['thumbnail', 'medium', 'large'],
      ],
    ];

    $mappings = [];
    $image_styles_used = [];

    $this->invokeProtectedMethod('processResponsiveMapping', [
      $mapping,
      &$mappings,
      &$image_styles_used,
    ]);

    $this->assertNotEmpty($mappings);
    // @phpstan-ignore offsetAccess.notFound
    $this->assertEquals('Mobile (2x)', $mappings[0]['breakpoint']);
    // @phpstan-ignore offsetAccess.notFound
    $this->assertEquals('thumbnail, medium, large', $mappings[0]['image_style']);
    $this->assertContains('thumbnail', $image_styles_used);
    $this->assertContains('medium', $image_styles_used);
    $this->assertContains('large', $image_styles_used);
  }

  /**
   * Tests buildResponsiveStyleData with empty fallback style.
   *
   * @covers ::analyzeResponsiveStyles
   * @covers ::buildResponsiveStyleData
   * @covers ::processResponsiveMapping
   */
  public function testBuildResponsiveStyleDataWithEmptyFallback(): void {
    $this->moduleHandler->method('moduleExists')
      ->with('responsive_image')
      ->willReturn(TRUE);

    $mapping = [
      'breakpoint_id' => 'theme.desktop',
      'multiplier' => '1x',
      'image_mapping_type' => 'image_style',
      'image_mapping' => 'hero_large',
    ];

    // Create style with empty fallback.
    $style = $this->createMockResponsiveStyle('hero', 'Hero', [$mapping], '');
    $this->setUpEntityStorage('responsive_image_style', [$style]);

    $result = $this->invokeProtectedMethod('analyzeResponsiveStyles', []);

    $this->assertArrayHasKey('hero', $result['styles']);
    $hero = $result['styles']['hero'];
    $this->assertEquals('Hero', $hero['label']);
    $this->assertSame('', $hero['fallback_image_style']);
    // When fallback is empty, it should not be in image_styles_used.
    $this->assertContains('hero_large', $hero['image_styles_used']);
    $this->assertEquals(1, $hero['image_styles_count']);
  }

  /**
   * Tests analyzeCkeditorStyles exception handling.
   *
   * @covers ::analyzeCkeditorStyles
   * @covers ::collectCkeditorViewModes
   */
  public function testAnalyzeCkeditorStylesWithException(): void {
    $this->moduleHandler->method('moduleExists')
      ->willReturnCallback(function (string $module): bool {
        return in_array($module, ['ckeditor5', 'media'], TRUE);
      });

    // Set up storage to throw exception.
    $storage = $this->createMock(EntityStorageInterface::class);
    $storage->method('loadMultiple')
      ->willThrowException(new \Exception('Storage error'));

    $this->entityTypeManager->method('getStorage')
      ->with('filter_format')
      ->willReturn($storage);

    $image_styles = ['styles' => []];

    $result = $this->invokeProtectedMethod('analyzeCkeditorStyles', [$image_styles]);

    // Should return empty entries but maintain stats structure.
    $this->assertEmpty($result['entries']);
    $this->assertEmpty($result['used_image_styles']);
    $this->assertEquals(0, $result['stats']['total_entries']);
    $this->assertTrue($result['stats']['has_ckeditor']);
    $this->assertTrue($result['stats']['has_media']);
  }

  /**
   * Tests buildStyleSummaryEntry when responsive_image module is not installed.
   *
   * @covers ::buildImageStylesSummary
   * @covers ::buildStyleSummaryEntry
   * @covers ::collectStyleUsageContext
   */
  public function testBuildStyleSummaryEntryWithNullValues(): void {
    $this->moduleHandler->method('moduleExists')
      ->with('responsive_image')
      ->willReturn(FALSE);

    $image_styles = [
      'styles' => [
        'thumbnail' => [
          'label' => 'Thumbnail',
          'effects_count' => 2,
        ],
      ],
    ];

    $image_fields = [
      'used_image_styles' => ['thumbnail'],
    ];

    $responsive_styles = [
      'styles' => [],
    ];

    $ckeditor_styles = [
      'used_image_styles' => [],
      'stats' => [
        'has_ckeditor' => FALSE,
        'has_media' => FALSE,
      ],
    ];

    $result = $this->invokeProtectedMethod('buildImageStylesSummary', [
      $image_styles,
      $image_fields,
      $responsive_styles,
      $ckeditor_styles,
    ]);

    $this->assertArrayHasKey('thumbnail', $result);
    $summary = $result['thumbnail'];

    // When responsive_image not installed, in_responsive should be NULL.
    $this->assertNull($summary['in_responsive']);
    // When CKEditor not available, in_ckeditor should be NULL.
    $this->assertNull($summary['in_ckeditor']);
    // But in_displays should still be tracked.
    $this->assertTrue($summary['in_displays']);
    $this->assertTrue($summary['is_used']);
  }

  /**
   * Tests processImageStyleMapping with empty mapping data.
   *
   * @covers ::processResponsiveMapping
   * @covers ::processImageStyleMapping
   */
  public function testProcessImageStyleMappingWithEmptyData(): void {
    $this->moduleHandler->method('moduleExists')
      ->with('responsive_image')
      ->willReturn(TRUE);

    // Test with empty image_mapping value - should return early.
    $mapping = [
      'breakpoint_id' => 'theme.tablet',
      'multiplier' => '1x',
      'image_mapping_type' => 'image_style',
    // Empty string - should trigger early return.
      'image_mapping' => '',
    ];

    $mappings = [];
    $image_styles_used = [];

    $this->invokeProtectedMethod('processResponsiveMapping', [
      $mapping,
      &$mappings,
      &$image_styles_used,
    ]);

    $this->assertEmpty($mappings);
    $this->assertEmpty($image_styles_used);

    // Test with null image_mapping.
    $mapping2 = [
      'breakpoint_id' => 'theme.mobile',
      'multiplier' => '1x',
      'image_mapping_type' => 'image_style',
    // Null value - should trigger early return.
      'image_mapping' => NULL,
    ];

    $mappings2 = [];
    $image_styles_used2 = [];

    $this->invokeProtectedMethod('processResponsiveMapping', [
      $mapping2,
      &$mappings2,
      &$image_styles_used2,
    ]);

    $this->assertEmpty($mappings2);
    $this->assertEmpty($image_styles_used2);
  }

  /**
   * Creates a mock image effect.
   *
   * @param string $plugin_id
   *   The effect plugin ID.
   * @param array<string, mixed> $data
   *   The effect data.
   *
   * @return object
   *   The mock effect.
   */
  protected function createMockEffect(string $plugin_id, array $data): object {
    $effect = $this->createMock(ImageEffectInterface::class);
    $effect->method('getPluginId')->willReturn($plugin_id);
    $effect->method('getConfiguration')->willReturn(['id' => $plugin_id, 'data' => $data]);
    return $effect;
  }

  /**
   * Tests that responsive images can be declared not required.
   *
   * @covers ::analyzeModules
   * @covers ::requiresResponsiveImages
   */
  public function testResponsiveImageNotRequired(): void {
    $this->moduleHandler->method('moduleExists')->willReturn(FALSE);

    $this->setProtectedProperty('configFactory', $this->getConfigFactoryStub([
      'audit_images.settings' => ['require_responsive_image' => TRUE],
    ]));
    $required = $this->invokeProtectedMethod('analyzeModules');
    $this->setProtectedProperty('configFactory', $this->getConfigFactoryStub([
      'audit_images.settings' => ['require_responsive_image' => FALSE],
    ]));
    $not_required = $this->invokeProtectedMethod('analyzeModules');

    $this->assertSame(1, $required['stats']['missing_count']);
    $this->assertSame(0, $not_required['stats']['missing_count']);
    $by_code = array_column($not_required['results'], NULL, 'code');
    $this->assertSame('info', $by_code['MISSING_ESSENTIAL_MODULE']['severity']);
  }

  /**
   * Tests which image styles are small enough to skip responsive images.
   *
   * @param list<array{string, array<string, mixed>}> $effects
   *   Effect plugin IDs and data.
   * @param bool $expected
   *   Whether the style is small.
   *
   * @covers ::isSmallImageStyle
   * @dataProvider smallImageStyleProvider
   */
  #[DataProvider('smallImageStyleProvider')]
  public function testIsSmallImageStyle(array $effects, bool $expected): void {
    $style = $this->createMockImageStyle('test', 'Test', array_map(
      fn (array $effect): object => $this->createMockEffect($effect[0], $effect[1]),
      $effects,
    ));
    $storage = $this->createMock(EntityStorageInterface::class);
    $storage->method('load')->with('test')->willReturn($style);
    $this->entityTypeManager->method('getStorage')->with('image_style')->willReturn($storage);

    $this->assertSame($expected, $this->invokeProtectedMethod('isSmallImageStyle', ['test']));
  }

  /**
   * Data provider for testIsSmallImageStyle().
   *
   * @return array<string, array{list<array{string, array<string, mixed>}>, bool}>
   *   The effects and whether the style is small.
   */
  public static function smallImageStyleProvider(): array {
    return [
      'thumbnail' => [[['image_scale', ['width' => 100, 'height' => 100]]], TRUE],
      'small crop' => [[['image_scale_and_crop', ['width' => 220, 'height' => 220]]], TRUE],
      'wide' => [[['image_scale', ['width' => 1090, 'height' => NULL]]], FALSE],
      'height only' => [[['image_scale', ['width' => NULL, 'height' => 100]]], FALSE],
      'no effects' => [[], FALSE],
    ];
  }

  /**
   * Tests that the WebP module is not recommended when styles convert.
   *
   * @covers ::analyzeModules
   * @covers ::stylesConvertToModernFormat
   */
  public function testWebpNotRecommendedWhenStylesConvert(): void {
    $this->moduleHandler->method('moduleExists')->willReturn(FALSE);
    $styles = [
      'styles' => [
        'large' => ['effects' => [['id' => 'image_convert', 'configuration' => ['data' => ['extension' => 'webp']]]]],
      ],
    ];

    $converting = array_column(array_column($this->invokeProtectedMethod('analyzeModules', [$styles])['results'], 'details'), 'module');
    $plain = array_column(array_column($this->invokeProtectedMethod('analyzeModules', [[]])['results'], 'details'), 'module');

    $this->assertNotContains('webp', $converting);
    $this->assertContains('webp', $plain);
  }

  /**
   * Tests that an explicit eager loading is left out of the lazy stats.
   *
   * @covers ::analyzeFormatter
   * @covers ::updateLazyLoadingStats
   */
  public function testExplicitEagerLoadingIsNotCounted(): void {
    $stats = ['fields_with_lazy_loading' => 0, 'fields_without_lazy_loading' => 0];
    foreach (['lazy', 'eager', 'lazy'] as $loading) {
      $analysis = $this->invokeProtectedMethod('analyzeFormatter', ['image', [
        'image_style' => 'large',
        'image_loading' => ['attribute' => $loading],
      ],
      ]);
      $this->invokeProtectedMethod('updateLazyLoadingStats', [$analysis, &$stats]);
    }

    $this->assertSame(['fields_with_lazy_loading' => 2, 'fields_without_lazy_loading' => 0], $stats);
  }

}
