<?php

declare(strict_types=1);

namespace Drupal\Tests\audit_blocks\Unit\Plugin\AuditAnalyzer;

use Drupal\Core\Entity\EntityViewBuilderInterface;
use Drupal\block\BlockInterface;
use Drupal\Core\Block\BlockPluginInterface;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Cache\Context\CacheContextsManager;
use Drupal\audit\Service\AuditComponentBuilder;
use Drupal\audit_blocks\Plugin\AuditAnalyzer\BlocksAnalyzer;
use Drupal\Core\Cache\Cache;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\Query\QueryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Plugin\Context\ContextRepositoryInterface;
use Drupal\Core\Render\RendererInterface;
use Drupal\Tests\UnitTestCase;
use Drupal\Tests\audit\Unit\AnalyzerReflectionTrait;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Unit tests for BlocksAnalyzer plugin.
 *
 * Tests the analysis of block configuration including cache settings,
 * placements, types, and score calculation.
 *
 * @coversDefaultClass \Drupal\audit_blocks\Plugin\AuditAnalyzer\BlocksAnalyzer
 * @group audit
 */
#[Group('audit')]
#[AllowMockObjectsWithoutExpectations]
class BlocksAnalyzerTest extends UnitTestCase {

  use AnalyzerReflectionTrait;

  /**
   * The mocked entity type manager.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected $entityTypeManager;

  /**
   * The mocked module handler.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\Core\Extension\ModuleHandlerInterface
   */
  protected $moduleHandler;

  /**
   * The mocked context repository.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\Core\Plugin\Context\ContextRepositoryInterface
   */
  protected $contextRepository;

  /**
   * The mocked renderer.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\Core\Render\RendererInterface
   */
  protected $renderer;

  /**
   * The mocked component builder.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\audit\Service\AuditComponentBuilder
   */
  protected $componentBuilder;

  /**
   * The analyzer under test.
   *
   * @var \Drupal\audit_blocks\Plugin\AuditAnalyzer\BlocksAnalyzer
   */
  protected $analyzer;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->entityTypeManager = $this->createMock(EntityTypeManagerInterface::class);
    $this->moduleHandler = $this->createMock(ModuleHandlerInterface::class);
    $this->contextRepository = $this->createMock(ContextRepositoryInterface::class);
    $this->renderer = $this->createMock(RendererInterface::class);
    $this->componentBuilder = $this->createMock(AuditComponentBuilder::class);

    $plugin_definition = [
      'id' => 'blocks',
      'label' => 'Blocks Analyzer',
      'description' => 'Analyzes block types, block placements, and cache configuration.',
      'menu_title' => 'Blocks',
      'output_directory' => 'blocks',
      'weight' => 2,
    ];

    $this->analyzer = new BlocksAnalyzer(
      [],
      'blocks',
      $plugin_definition,
    );

    // Inject dependencies via reflection.
    $this->setProtectedProperty('entityTypeManager', $this->entityTypeManager);
    $this->setProtectedProperty('moduleHandler', $this->moduleHandler);
    $this->setProtectedProperty('contextRepository', $this->contextRepository);
    $this->setProtectedProperty('renderer', $this->renderer);
    $this->setProtectedProperty('ui', $this->componentBuilder);
    $this->setProtectedProperty('configFactory', $this->getConfigFactoryStub(['audit_blocks.settings' => []]));

    // Set up string translation using UnitTestCase helper.
    /** @var \Drupal\Core\StringTranslation\TranslationInterface $translationStub */
    $translationStub = $this->getStringTranslationStub();
    $this->analyzer->setStringTranslation($translationStub);
  }

  /**
   * Sets up the entity type manager with mock block storage.
   *
   * @param array<string, \Drupal\block\BlockInterface> $blocks
   *   Array of mock block entities.
   */
  protected function setUpBlockStorage(array $blocks): void {
    $storage = $this->createMock(EntityStorageInterface::class);
    $storage->method('loadMultiple')->willReturn($blocks);
    $this->entityTypeManager->method('getStorage')
      ->with('block')
      ->willReturn($storage);
  }

  /**
   * Tests the analyze method.
   *
   * @covers ::analyze
   */
  public function testAnalyze(): void {
    $this->setUpBlockStorage([]);
    $result = $this->analyzer->analyze();
    $this->assertArrayHasKey('_files', $result);
    $this->assertArrayHasKey('score', $result);
  }

  /**
   * Tests the getAuditChecks method.
   *
   * @covers ::getAuditChecks
   */
  public function testGetAuditChecks(): void {
    $checks = $this->analyzer->getAuditChecks();
    $this->assertArrayHasKey('cache_issues', $checks);
    $this->assertArrayHasKey('disabled_blocks', $checks);
    $this->assertArrayHasKey('block_types', $checks);
    $this->assertArrayHasKey('block_inventory', $checks);
  }

  /**
   * Tests the calculateCacheScore method.
   *
   * @covers ::calculateCacheScore
   */
  public function testCalculateCacheScore(): void {
    // Test with no blocks enabled (perfect score).
    $result = $this->invokeProtectedMethod('calculateCacheScore', [0, 0]);
    $this->assertIsInt($result);
    $this->assertEquals(100, $result);

    // Test with enabled blocks and some missing cache.
    $result = $this->invokeProtectedMethod('calculateCacheScore', [10, 2]);
    $this->assertIsInt($result);
    $this->assertGreaterThanOrEqual(0, $result);
    $this->assertLessThanOrEqual(100, $result);
  }

  /**
   * Tests the formatMaxAge method.
   *
   * @covers ::formatMaxAge
   */
  public function testFormatMaxAge(): void {
    $result = $this->invokeProtectedMethod('formatMaxAge', [Cache::PERMANENT]);
    $this->assertIsString($result);

    $result = $this->invokeProtectedMethod('formatMaxAge', [0]);
    $this->assertIsString($result);

    $result = $this->invokeProtectedMethod('formatMaxAge', [3600]);
    $this->assertIsString($result);
  }

  /**
   * Tests the getPluginType method.
   *
   * @covers ::getPluginType
   */
  public function testGetPluginType(): void {
    $result = $this->invokeProtectedMethod('getPluginType', ['system_powered_by_block']);
    $this->assertIsString($result);

    $result = $this->invokeProtectedMethod('getPluginType', ['block_content:uuid']);
    $this->assertIsString($result);
  }

  /**
   * Tests the calculateScores method.
   *
   * @covers ::calculateScores
   */
  public function testCalculateScores(): void {
    $blockPlacements = [
      'stats' => [
        'total' => 10,
        'enabled' => 8,
        'disabled' => 2,
        'no_cache' => 1,
      ],
    ];
    $result = $this->invokeProtectedMethod('calculateScores', [$blockPlacements]);
    $this->assertIsArray($result);
  }

  /**
   * Tests the checkRequirements method.
   *
   * @covers ::checkRequirements
   */
  public function testCheckRequirements(): void {
    $result = $this->analyzer->checkRequirements();
    // @phpstan-ignore method.alreadyNarrowedType
    $this->assertIsArray($result);
  }

  /**
   * Tests the calculateDisabledScore method.
   *
   * @covers ::calculateDisabledScore
   */
  public function testCalculateDisabledScore(): void {
    $result = $this->invokeProtectedMethod('calculateDisabledScore', [10, 2]);
    $this->assertIsInt($result);
    $this->assertGreaterThanOrEqual(0, $result);
    $this->assertLessThanOrEqual(100, $result);
  }

  /**
   * Tests the extractCacheMetadataFromRenderArray method.
   *
   * @covers ::extractCacheMetadataFromRenderArray
   */
  public function testExtractCacheMetadataFromRenderArray(): void {
    // Set up container with cache_contexts_manager service.
    $cacheContextsManager = $this->createMock(CacheContextsManager::class);
    $cacheContextsManager->method('assertValidTokens')->willReturn(TRUE);
    $container = new ContainerBuilder();
    $container->set('cache_contexts_manager', $cacheContextsManager);
    \Drupal::setContainer($container);

    $build = [
      '#cache' => [
        'contexts' => ['user'],
        'tags' => ['node:1'],
        'max-age' => 3600,
      ],
    ];
    $result = $this->invokeProtectedMethod('extractCacheMetadataFromRenderArray', [$build]);
    $this->assertInstanceOf(CacheableMetadata::class, $result);
  }

  /**
   * Tests the getBlockCacheInfo method.
   *
   * @covers ::getBlockCacheInfo
   */
  public function testGetBlockCacheInfo(): void {
    // Create a mock block plugin with proper cache metadata methods.
    $plugin = $this->createMock(BlockPluginInterface::class);
    $plugin->method('getCacheContexts')->willReturn([]);
    $plugin->method('getCacheTags')->willReturn([]);
    $plugin->method('getCacheMaxAge')->willReturn(0);

    $block = $this->createMock(BlockInterface::class);
    $block->method('getPlugin')->willReturn($plugin);
    $block->method('getCacheMaxAge')->willReturn(3600);
    $block->method('getCacheContexts')->willReturn([]);
    $block->method('getCacheTags')->willReturn([]);

    // Mock view builder for getBlockCacheInfo.
    $viewBuilder = $this->createMock(EntityViewBuilderInterface::class);
    $viewBuilder->method('view')->willReturn([
      '#cache' => [
        'contexts' => [],
        'tags' => [],
        'max-age' => 3600,
      ],
    ]);
    $this->entityTypeManager->method('getViewBuilder')
      ->with('block')
      ->willReturn($viewBuilder);

    $result = $this->invokeProtectedMethod('getBlockCacheInfo', [$block]);
    $this->assertIsArray($result);
  }

  /**
   * Tests the getBlockPlacementsData method.
   *
   * @covers ::getBlockPlacementsData
   */
  public function testGetBlockPlacementsData(): void {
    $storage = $this->createMock(EntityStorageInterface::class);
    $storage->method('loadMultiple')->willReturn([]);
    $this->entityTypeManager->method('getStorage')
      ->with('block')
      ->willReturn($storage);
    $result = $this->invokeProtectedMethod('getBlockPlacementsData', []);
    $this->assertIsArray($result);
  }

  /**
   * Tests the getBlockTypesData method.
   *
   * @covers ::getBlockTypesData
   */
  public function testGetBlockTypesData(): void {
    $result = $this->invokeProtectedMethod('getBlockTypesData', []);
    $this->assertIsArray($result);
  }

  /**
   * Tests buildConfigurationForm returns the ignored blocks textarea.
   *
   * @covers ::buildConfigurationForm
   */
  public function testBuildConfigurationForm(): void {
    $result = $this->analyzer->buildConfigurationForm([]);
    $this->assertSame(['ignored_blocks'], array_keys($result));
    $this->assertSame('textarea', $result['ignored_blocks']['#type']);
    $this->assertSame('', $result['ignored_blocks']['#default_value']);

    $result = $this->analyzer->buildConfigurationForm(['ignored_blocks' => 'facetsblock']);
    $this->assertSame('facetsblock', $result['ignored_blocks']['#default_value']);
  }

  /**
   * Tests buildCacheIssuesFile acknowledges the listed blocks.
   *
   * @covers ::buildCacheIssuesFile
   */
  public function testBuildCacheIssuesFileAcknowledged(): void {
    $base = [
      'plugin_id' => 'system_main_block',
      'plugin_type' => 'system',
      'region' => 'content',
      'theme' => 'olivero',
      'status' => TRUE,
      'cache_max_age' => 0,
      'cache_tags' => [],
      'cache_contexts' => [],
    ];
    $blocks = [
      ['id' => 'facetsblock', 'label' => 'Facets Block', 'has_cache_issue' => TRUE, 'cache_issue_acknowledged' => TRUE] + $base,
      ['id' => 'other', 'label' => 'Other', 'has_cache_issue' => TRUE, 'cache_issue_acknowledged' => FALSE] + $base,
      ['id' => 'cached', 'label' => 'Cached', 'has_cache_issue' => FALSE, 'cache_issue_acknowledged' => FALSE] + $base,
    ];
    $stats = ['enabled' => 4, 'no_cache' => 2, 'no_cache_acknowledged' => 1];

    $result = $this->invokeProtectedMethod('buildCacheIssuesFile', [$blocks, $stats]);

    $this->assertSame(1, $result['summary']['warnings']);
    $this->assertCount(2, $result['results']);
    $this->assertSame('info', $result['results'][0]['severity']);
    $this->assertSame('Block "Facets Block" has no cache configured (max-age: 0). (acknowledged: allowed to have no cache in the Blocks audit settings)', $result['results'][0]['message']);
    $this->assertSame('facetsblock', $result['results'][0]['details']['id']);
    $this->assertTrue($result['results'][0]['details']['acknowledged']);
    $this->assertSame('warning', $result['results'][1]['severity']);
    $this->assertArrayNotHasKey('acknowledged', $result['results'][1]['details']);
    $this->assertSame(1, $result['stats']['no_cache_count']);
    $this->assertSame(1, $result['stats']['acknowledged_count']);
    $this->assertSame(25.0, $result['stats']['percentage']);
  }

  /**
   * Tests calculateScores leaves the acknowledged blocks out of the score.
   *
   * @covers ::calculateScores
   * @dataProvider acknowledgedScoreProvider
   */
  #[DataProvider('acknowledgedScoreProvider')]
  public function testCalculateScoresWithAcknowledged(
    int $enabled,
    int $noCache,
    ?int $acknowledged,
    int $expectedScore,
    string $expectedDescription,
  ): void {
    $stats = [
      'total' => $enabled,
      'enabled' => $enabled,
      'disabled' => 0,
      'no_cache' => $noCache,
    ];
    if ($acknowledged !== NULL) {
      $stats['no_cache_acknowledged'] = $acknowledged;
    }

    $result = $this->invokeProtectedMethod('calculateScores', [['stats' => $stats]]);

    $this->assertSame($expectedScore, $result['factors']['cache_issues']['score']);
    $this->assertSame($expectedDescription, $result['factors']['cache_issues']['description']);
  }

  /**
   * Data provider for testCalculateScoresWithAcknowledged.
   *
   * @return array<string, array{int, int, int|null, int, string}>
   *   Test scenarios.
   */
  public static function acknowledgedScoreProvider(): array {
    return [
      'none acknowledged' => [22, 2, 0, 87, '2 enabled blocks have no cache configured'],
      'all acknowledged' => [22, 2, 2, 100, 'All enabled blocks have cache configured'],
      'one acknowledged' => [4, 2, 1, 63, '1 enabled blocks have no cache configured'],
      'more acknowledged than uncached' => [4, 1, 3, 100, 'All enabled blocks have cache configured'],
      'key absent' => [10, 2, NULL, 70, '2 enabled blocks have no cache configured'],
    ];
  }

  /**
   * Tests the cache issue item severity for acknowledged findings.
   *
   * @covers ::buildCacheIssueItem
   */
  public function testCacheIssueItemSeverity(): void {
    $item = $this->invokeProtectedMethod('buildCacheIssueItem', [['severity' => 'info', 'details' => []]]);
    $this->assertNull($item['severity']);

    $item = $this->invokeProtectedMethod('buildCacheIssueItem', [['severity' => 'warning', 'details' => []]]);
    $this->assertSame('warning', $item['severity']);

    $item = $this->invokeProtectedMethod('buildCacheIssueItem', [['details' => []]]);
    $this->assertSame('warning', $item['severity']);
  }

  /**
   * Tests buildSectionFiles creates all expected sections.
   *
   * @covers ::buildSectionFiles
   */
  public function testBuildSectionFiles(): void {
    $blockTypes = [
      'enabled' => TRUE,
      'types' => [
        ['id' => 'basic', 'label' => 'Basic block', 'description' => 'A basic block.', 'block_count' => 3],
      ],
    ];
    $blockPlacements = [
      'blocks' => [
        [
          'id' => 'block1',
          'label' => 'Block 1',
          'plugin_id' => 'system_powered_by_block',
          'plugin_type' => 'system',
          'region' => 'footer',
          'theme' => 'olivero',
          'status' => TRUE,
          'weight' => 0,
          'cache_max_age' => Cache::PERMANENT,
          'cache_max_age_formatted' => 'Permanent',
          'cache_tags' => [],
          'cache_contexts' => [],
          'has_cache_issue' => FALSE,
        ],
      ],
      'stats' => [
        'total' => 1,
        'enabled' => 1,
        'disabled' => 0,
        'no_cache' => 0,
        'permanent_cache' => 1,
        'time_based_cache' => 0,
        'by_region' => ['footer' => 1],
        'by_theme' => ['olivero' => 1],
        'by_plugin_type' => ['system' => 1],
      ],
    ];

    $result = $this->invokeProtectedMethod('buildSectionFiles', [
      $blockTypes,
      $blockPlacements,
    ]);

    $this->assertArrayHasKey('cache_issues', $result);
    $this->assertArrayHasKey('disabled_blocks', $result);
    $this->assertArrayHasKey('block_types', $result);
    $this->assertArrayHasKey('block_inventory', $result);
  }

  /**
   * Tests buildCacheIssuesFile with no cache issues.
   *
   * @covers ::buildCacheIssuesFile
   */
  public function testBuildCacheIssuesFileNone(): void {
    $blocks = [
      [
        'id' => 'block1',
        'label' => 'Block 1',
        'status' => TRUE,
        'has_cache_issue' => FALSE,
        'cache_max_age' => Cache::PERMANENT,
      ],
    ];
    $stats = ['enabled' => 1, 'no_cache' => 0];

    $result = $this->invokeProtectedMethod('buildCacheIssuesFile', [
      $blocks, $stats,
    ]);

    $this->assertEquals(0, $result['summary']['warnings']);
    $this->assertEmpty($result['results']);
    $this->assertEquals(1, $result['stats']['total_enabled']);
  }

  /**
   * Tests buildCacheIssuesFile with cache issues present.
   *
   * @covers ::buildCacheIssuesFile
   */
  public function testBuildCacheIssuesFileWithIssues(): void {
    $blocks = [
      [
        'id' => 'block_nocache',
        'label' => 'No Cache Block',
        'plugin_id' => 'views_block:test',
        'plugin_type' => 'views_block',
        'region' => 'content',
        'theme' => 'olivero',
        'status' => TRUE,
        'has_cache_issue' => TRUE,
        'cache_max_age' => 0,
        'cache_tags' => ['node_list'],
        'cache_contexts' => ['user'],
      ],
    ];
    $stats = ['enabled' => 1, 'no_cache' => 1];

    $result = $this->invokeProtectedMethod('buildCacheIssuesFile', [
      $blocks, $stats,
    ]);

    $this->assertEquals(1, $result['summary']['warnings']);
    $this->assertCount(1, $result['results']);
    $this->assertEquals('BLOCK_NO_CACHE', $result['results'][0]['code']);
  }

  /**
   * Tests buildDisabledBlocksFile with no disabled blocks.
   *
   * @covers ::buildDisabledBlocksFile
   */
  public function testBuildDisabledBlocksFileNone(): void {
    $blocks = [
      [
        'id' => 'block1',
        'label' => 'Block 1',
        'status' => TRUE,
      ],
    ];
    $stats = ['total' => 1, 'disabled' => 0];

    $result = $this->invokeProtectedMethod('buildDisabledBlocksFile', [
      $blocks, $stats,
    ]);

    $this->assertEquals(0, $result['summary']['warnings']);
    $this->assertEmpty($result['results']);
  }

  /**
   * Tests buildDisabledBlocksFile with disabled blocks.
   *
   * @covers ::buildDisabledBlocksFile
   */
  public function testBuildDisabledBlocksFileWithDisabled(): void {
    $blocks = [
      [
        'id' => 'disabled_block',
        'label' => 'Disabled Block',
        'plugin_id' => 'system_branding_block',
        'plugin_type' => 'system',
        'region' => 'header',
        'theme' => 'olivero',
        'status' => FALSE,
      ],
    ];
    $stats = ['total' => 1, 'disabled' => 1];

    $result = $this->invokeProtectedMethod('buildDisabledBlocksFile', [
      $blocks, $stats,
    ]);

    $this->assertEquals(1, $result['summary']['warnings']);
    $this->assertCount(1, $result['results']);
    $this->assertEquals('BLOCK_DISABLED', $result['results'][0]['code']);
  }

  /**
   * Tests buildBlockTypesFile when block_content is disabled.
   *
   * @covers ::buildBlockTypesFile
   */
  public function testBuildBlockTypesFileModuleDisabled(): void {
    $blockTypesData = [
      'enabled' => FALSE,
      'types' => [],
    ];

    $result = $this->invokeProtectedMethod('buildBlockTypesFile', [
      $blockTypesData,
    ]);

    $this->assertFalse($result['block_content_enabled']);
    $this->assertEmpty($result['types']);
    $this->assertCount(1, $result['results']);
    $this->assertEquals('NO_BLOCK_CONTENT_MODULE', $result['results'][0]['code']);
  }

  /**
   * Tests buildBlockTypesFile with block types present.
   *
   * @covers ::buildBlockTypesFile
   */
  public function testBuildBlockTypesFileWithTypes(): void {
    $blockTypesData = [
      'enabled' => TRUE,
      'types' => [
        ['id' => 'basic', 'label' => 'Basic block', 'description' => 'A basic block.', 'block_count' => 5],
        ['id' => 'hero', 'label' => 'Hero block', 'description' => 'A hero block.', 'block_count' => 2],
      ],
    ];

    $result = $this->invokeProtectedMethod('buildBlockTypesFile', [
      $blockTypesData,
    ]);

    $this->assertTrue($result['block_content_enabled']);
    $this->assertCount(2, $result['types']);
    $this->assertEquals(2, $result['total_types']);
    $this->assertCount(2, $result['results']);
  }

  /**
   * Tests buildBlockInventoryFile.
   *
   * @covers ::buildBlockInventoryFile
   */
  public function testBuildBlockInventoryFile(): void {
    $blocks = [
      [
        'id' => 'block1',
        'label' => 'Block 1',
        'status' => TRUE,
        'cache_max_age' => Cache::PERMANENT,
      ],
    ];
    $stats = [
      'total' => 1,
      'enabled' => 1,
      'disabled' => 0,
      'no_cache' => 0,
      'permanent_cache' => 1,
      'time_based_cache' => 0,
    ];

    $result = $this->invokeProtectedMethod('buildBlockInventoryFile', [
      $blocks, $stats,
    ]);

    $this->assertCount(1, $result['blocks']);
    $this->assertEquals(1, $result['totals']['total']);
    $this->assertEquals(1, $result['totals']['enabled']);
    $this->assertEquals(0, $result['totals']['disabled']);
  }

  /**
   * Tests buildCheckContent dispatches to correct method.
   *
   * @covers ::buildCheckContent
   */
  public function testBuildCheckContentCacheIssues(): void {
    $this->componentBuilder->method('buildIssueListFromResults')
      ->willReturn(['issues' => []]);

    $data = [
      '_files' => [
        'cache_issues' => [
          'results' => [],
          'summary' => ['errors' => 0, 'warnings' => 0, 'notices' => 0],
          'stats' => ['total_enabled' => 5, 'no_cache_count' => 0],
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent('cache_issues', $data);
    // @phpstan-ignore method.alreadyNarrowedType
    $this->assertNotNull($result);
  }

  /**
   * Tests buildCheckContent for disabled_blocks.
   *
   * @covers ::buildCheckContent
   */
  public function testBuildCheckContentDisabledBlocks(): void {
    $this->componentBuilder->method('buildIssueListFromResults')
      ->willReturn(['issues' => []]);

    $data = [
      '_files' => [
        'disabled_blocks' => [
          'results' => [],
          'summary' => ['errors' => 0, 'warnings' => 0, 'notices' => 0],
          'stats' => ['total' => 10, 'disabled_count' => 0],
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent('disabled_blocks', $data);
    // @phpstan-ignore method.alreadyNarrowedType
    $this->assertNotNull($result);
  }

  /**
   * Tests buildCheckContent for block_types.
   *
   * @covers ::buildCheckContent
   */
  public function testBuildCheckContentBlockTypes(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#markup' => 'info']);

    $data = [
      '_files' => [
        'block_types' => [
          'block_content_enabled' => FALSE,
          'types' => [],
          'results' => [],
          'summary' => ['errors' => 0, 'warnings' => 0, 'notices' => 0],
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent('block_types', $data);
    // @phpstan-ignore method.alreadyNarrowedType
    $this->assertNotNull($result);
  }

  /**
   * Tests buildCheckContent for block_inventory.
   *
   * @covers ::buildCheckContent
   */
  public function testBuildCheckContentBlockInventory(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#markup' => 'info']);

    $data = [
      '_files' => [
        'block_inventory' => [
          'blocks' => [],
          'totals' => [
            'total' => 0,
            'enabled' => 0,
            'disabled' => 0,
            'no_cache' => 0,
            'permanent_cache' => 0,
            'time_based_cache' => 0,
          ],
          'results' => [],
          'summary' => ['errors' => 0, 'warnings' => 0, 'notices' => 0],
        ],
      ],
    ];

    $result = $this->analyzer->buildCheckContent('block_inventory', $data);
    // @phpstan-ignore method.alreadyNarrowedType
    $this->assertNotNull($result);
  }

  /**
   * Tests buildCheckContent returns empty for unknown check.
   *
   * @covers ::buildCheckContent
   */
  public function testBuildCheckContentUnknown(): void {
    $result = $this->analyzer->buildCheckContent('nonexistent', []);
    $this->assertEmpty($result);
  }

  /**
   * Tests buildCacheIssuesContent with no issues.
   *
   * @covers ::buildCacheIssuesContent
   */
  public function testBuildCacheIssuesContentEmpty(): void {
    $this->componentBuilder->method('buildIssueListFromResults')
      ->willReturn(['message' => 'All good']);

    $files = [
      'cache_issues' => [
        'results' => [],
        'stats' => ['total_enabled' => 10, 'no_cache_count' => 0],
      ],
    ];

    $result = $this->invokeProtectedMethod('buildCacheIssuesContent', [
      $files,
    ]);

    $this->assertIsArray($result);
  }

  /**
   * Tests buildDisabledBlocksContent with no disabled blocks.
   *
   * @covers ::buildDisabledBlocksContent
   */
  public function testBuildDisabledBlocksContentEmpty(): void {
    $this->componentBuilder->method('buildIssueListFromResults')
      ->willReturn(['message' => 'No disabled blocks']);

    $files = [
      'disabled_blocks' => [
        'results' => [],
        'stats' => ['total' => 5, 'disabled_count' => 0],
      ],
    ];

    $result = $this->invokeProtectedMethod('buildDisabledBlocksContent', [
      $files,
    ]);

    $this->assertIsArray($result);
  }

  /**
   * Tests buildBlockTypesContent when block_content is enabled with types.
   *
   * @covers ::buildBlockTypesContent
   */
  public function testBuildBlockTypesContentWithTypes(): void {
    $this->componentBuilder->method('header')
      ->willReturnCallback(function (string $label) {
        return ['#markup' => $label];
      });
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'row']);
    $this->componentBuilder->method('cell')
      ->willReturnCallback(function ($content) {
        return ['#markup' => (string) $content];
      });
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);

    $files = [
      'block_types' => [
        'block_content_enabled' => TRUE,
        'types' => [
          ['id' => 'basic', 'label' => 'Basic', 'description' => 'Test.', 'block_count' => 3],
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod('buildBlockTypesContent', [
      $files,
    ]);

    $this->assertIsArray($result);
    $this->assertArrayHasKey('table', $result);
  }

  /**
   * Tests buildBlockTypesContent when module is disabled.
   *
   * @covers ::buildBlockTypesContent
   */
  public function testBuildBlockTypesContentModuleDisabled(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#markup' => 'Not enabled']);

    $files = [
      'block_types' => [
        'block_content_enabled' => FALSE,
        'types' => [],
      ],
    ];

    $result = $this->invokeProtectedMethod('buildBlockTypesContent', [
      $files,
    ]);

    $this->assertIsArray($result);
    $this->assertArrayHasKey('message', $result);
  }

  /**
   * Tests buildBlockTypesContent with no types defined.
   *
   * @covers ::buildBlockTypesContent
   */
  public function testBuildBlockTypesContentNoTypes(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#markup' => 'No types']);

    $files = [
      'block_types' => [
        'block_content_enabled' => TRUE,
        'types' => [],
      ],
    ];

    $result = $this->invokeProtectedMethod('buildBlockTypesContent', [
      $files,
    ]);

    $this->assertIsArray($result);
    $this->assertArrayHasKey('message', $result);
  }

  /**
   * Tests buildBlockInventoryContent with blocks present.
   *
   * @covers ::buildBlockInventoryContent
   */
  public function testBuildBlockInventoryContentWithBlocks(): void {
    $this->componentBuilder->method('header')
      ->willReturnCallback(function (string $label) {
        return ['#markup' => $label];
      });
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'row']);
    $this->componentBuilder->method('cell')
      ->willReturnCallback(function ($content) {
        return ['#markup' => (string) $content];
      });
    $this->componentBuilder->method('itemName')
      ->willReturn('Block 1 (block1)');
    $this->componentBuilder->method('icon')
      ->willReturn('icon');
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);

    $files = [
      'block_inventory' => [
        'blocks' => [
          [
            'id' => 'block1',
            'label' => 'Block 1',
            'region' => 'content',
            'theme' => 'olivero',
            'plugin_type' => 'system',
            'status' => TRUE,
            'cache_max_age' => Cache::PERMANENT,
            'cache_max_age_formatted' => 'Permanent',
          ],
        ],
        'totals' => [
          'total' => 1,
          'enabled' => 1,
          'disabled' => 0,
          'no_cache' => 0,
          'permanent_cache' => 1,
          'time_based_cache' => 0,
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod('buildBlockInventoryContent', [
      $files,
    ]);

    $this->assertIsArray($result);
    $this->assertArrayHasKey('summary', $result);
  }

  /**
   * Tests buildBlockInventoryContent with empty blocks.
   *
   * @covers ::buildBlockInventoryContent
   */
  public function testBuildBlockInventoryContentEmpty(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#markup' => 'No blocks']);

    $files = [
      'block_inventory' => [
        'blocks' => [],
        'totals' => [
          'total' => 0,
          'enabled' => 0,
          'disabled' => 0,
          'no_cache' => 0,
          'permanent_cache' => 0,
          'time_based_cache' => 0,
        ],
      ],
    ];

    $result = $this->invokeProtectedMethod('buildBlockInventoryContent', [
      $files,
    ]);

    $this->assertIsArray($result);
    $this->assertArrayHasKey('message', $result);
  }

  /**
   * Tests getPluginType with various plugin ID prefixes.
   *
   * @covers ::getPluginType
   * @dataProvider pluginTypeProvider
   */
  #[DataProvider('pluginTypeProvider')]
  public function testGetPluginTypeVariants(
    string $pluginId,
    string $expected,
  ): void {
    $result = $this->invokeProtectedMethod('getPluginType', [$pluginId]);
    $this->assertEquals($expected, $result);
  }

  /**
   * Data provider for testGetPluginTypeVariants.
   *
   * @return array<string, array{string, string}>
   *   Test scenarios.
   */
  public static function pluginTypeProvider(): array {
    return [
      'block_content' => ['block_content:basic', 'block_content'],
      'views_block' => ['views_block:recent_content', 'views_block'],
      'system' => ['system_powered_by_block', 'system'],
      'field_block' => ['field_block:node:body', 'field_block'],
      'extra_field_block' => [
        'extra_field_block:node:links',
        'extra_field_block',
      ],
      'inline_block' => ['inline_block:hero', 'inline_block'],
      'generic plugin' => ['my_custom_block', 'plugin'],
    ];
  }

  /**
   * Tests formatMaxAge with various max-age values.
   *
   * @covers ::formatMaxAge
   * @dataProvider formatMaxAgeProvider
   */
  #[DataProvider('formatMaxAgeProvider')]
  public function testFormatMaxAgeVariants(
    int $maxAge,
    string $expectedSubstring,
  ): void {
    $result = $this->invokeProtectedMethod('formatMaxAge', [$maxAge]);
    $this->assertIsString($result);
    $this->assertStringContainsString($expectedSubstring, $result);
  }

  /**
   * Data provider for testFormatMaxAgeVariants.
   *
   * @return array<string, array{int, string}>
   *   Test scenarios.
   */
  public static function formatMaxAgeProvider(): array {
    return [
      'permanent' => [Cache::PERMANENT, 'Permanent'],
      'no cache' => [0, 'No cache'],
      'negative/unknown' => [-2, 'Unknown'],
      'seconds' => [30, 'seconds'],
      'minutes' => [120, 'minutes'],
      'hours' => [7200, 'hours'],
      'days' => [172800, 'days'],
    ];
  }

  /**
   * Tests calculateCacheScore with various scenarios.
   *
   * @covers ::calculateCacheScore
   * @dataProvider cacheScoreProvider
   */
  #[DataProvider('cacheScoreProvider')]
  public function testCalculateCacheScoreVariants(
    int $enabled,
    int $noCache,
    int $expectedScore,
  ): void {
    $result = $this->invokeProtectedMethod('calculateCacheScore', [
      $enabled,
      $noCache,
    ]);
    $this->assertEquals($expectedScore, $result);
  }

  /**
   * Data provider for testCalculateCacheScoreVariants.
   *
   * @return array<string, array{int, int, int}>
   *   Test scenarios.
   */
  public static function cacheScoreProvider(): array {
    return [
      'no enabled blocks' => [0, 0, 100],
      'all cached' => [10, 0, 100],
      'some uncached' => [10, 2, 70],
      'all uncached' => [10, 10, 0],
      'high ratio' => [5, 5, 0],
    ];
  }

  /**
   * Tests calculateDisabledScore with various scenarios.
   *
   * @covers ::calculateDisabledScore
   * @dataProvider disabledScoreProvider
   */
  #[DataProvider('disabledScoreProvider')]
  public function testCalculateDisabledScoreVariants(
    int $total,
    int $disabled,
    int $expectedScore,
  ): void {
    $result = $this->invokeProtectedMethod('calculateDisabledScore', [
      $total,
      $disabled,
    ]);
    $this->assertEquals($expectedScore, $result);
  }

  /**
   * Data provider for testCalculateDisabledScoreVariants.
   *
   * @return array<string, array{int, int, int}>
   *   Test scenarios.
   */
  public static function disabledScoreProvider(): array {
    return [
      'no blocks' => [0, 0, 100],
      'no disabled' => [10, 0, 100],
      'one disabled' => [10, 1, 90],
      'three disabled' => [10, 3, 70],
      'six disabled hits minimum' => [10, 6, 40],
      'many disabled capped at 40' => [20, 10, 40],
    ];
  }

  /**
   * Tests calculateScores with no blocks (edge case).
   *
   * @covers ::calculateScores
   */
  public function testCalculateScoresEmpty(): void {
    $blockPlacements = [
      'stats' => [
        'total' => 0,
        'enabled' => 0,
        'disabled' => 0,
        'no_cache' => 0,
      ],
    ];
    $result = $this->invokeProtectedMethod('calculateScores', [
      $blockPlacements,
    ]);
    $this->assertArrayHasKey('factors', $result);
    $factors = $result['factors'];
    $this->assertEquals(100, $factors['cache_issues']['score']);
    $this->assertEquals(100, $factors['disabled_blocks']['score']);
  }

  /**
   * Tests calculateScores with issues present.
   *
   * @covers ::calculateScores
   */
  public function testCalculateScoresWithIssues(): void {
    $blockPlacements = [
      'stats' => [
        'total' => 10,
        'enabled' => 8,
        'disabled' => 2,
        'no_cache' => 3,
      ],
    ];
    $result = $this->invokeProtectedMethod('calculateScores', [
      $blockPlacements,
    ]);
    $factors = $result['factors'];
    $this->assertLessThan(100, $factors['cache_issues']['score']);
    $this->assertLessThan(100, $factors['disabled_blocks']['score']);
    $this->assertStringContainsString(
      '3',
      $factors['cache_issues']['description']
    );
    $this->assertStringContainsString(
      '2',
      $factors['disabled_blocks']['description']
    );
  }

  /**
   * Tests getBlockTypesData when block_content module exists.
   *
   * @covers ::getBlockTypesData
   */
  public function testGetBlockTypesDataWithModule(): void {
    $this->moduleHandler->method('moduleExists')
      ->with('block_content')
      ->willReturn(TRUE);

    // Mock block content type entity with label and getDescription.
    $type = new class() {

      /**
       * Returns the entity label.
       */
      public function label(): string {
        return 'Basic block';
      }

      /**
       * Returns the entity description.
       */
      public function getDescription(): string {
        return 'A basic block type.';
      }

    };

    $typeStorage = $this->createMock(EntityStorageInterface::class);
    $typeStorage->method('loadMultiple')->willReturn([
      'basic' => $type,
    ]);

    // Mock entity query for block_content.
    $query = $this->createMock(QueryInterface::class);
    $query->method('accessCheck')->willReturnSelf();
    $query->method('condition')->willReturnSelf();
    $query->method('count')->willReturnSelf();
    $query->method('execute')->willReturn(5);

    $contentStorage = $this->createMock(EntityStorageInterface::class);
    $contentStorage->method('getQuery')->willReturn($query);

    $this->entityTypeManager->method('getStorage')
      ->willReturnCallback(function (string $entityType) use ($typeStorage, $contentStorage) {
        return match ($entityType) {
          'block_content_type' => $typeStorage,
          'block_content' => $contentStorage,
          default => $this->createMock(EntityStorageInterface::class),
        };
      });

    $result = $this->invokeProtectedMethod('getBlockTypesData');

    $this->assertTrue($result['enabled']);
    $this->assertCount(1, $result['types']);
    $this->assertEquals('basic', $result['types'][0]['id']);
    $this->assertEquals('Basic block', $result['types'][0]['label']);
    $this->assertEquals(5, $result['types'][0]['block_count']);
  }

  /**
   * Tests getBlockTypesData when exception is thrown.
   *
   * @covers ::getBlockTypesData
   */
  public function testGetBlockTypesDataException(): void {
    $this->moduleHandler->method('moduleExists')
      ->with('block_content')
      ->willReturn(TRUE);

    $this->entityTypeManager->method('getStorage')
      ->willThrowException(new \Exception('Storage error'));

    $result = $this->invokeProtectedMethod('getBlockTypesData');

    $this->assertTrue($result['enabled']);
    $this->assertEmpty($result['types']);
  }

  /**
   * Tests getBlockCacheInfo when exception thrown by plugin.
   *
   * @covers ::getBlockCacheInfo
   */
  public function testGetBlockCacheInfoException(): void {
    $block = $this->createMock(BlockInterface::class);
    $block->method('getCacheMaxAge')
      ->willThrowException(new \Exception('Plugin error'));

    $result = $this->invokeProtectedMethod('getBlockCacheInfo', [$block]);

    $this->assertEquals(-1, $result['max_age']);
    $this->assertEquals('Unknown', $result['max_age_formatted']);
  }

  /**
   * Tests extractCacheMetadataFromRenderArray with nested children.
   *
   * @covers ::extractCacheMetadataFromRenderArray
   */
  public function testExtractCacheMetadataFromRenderArrayNested(): void {
    // Set up container with cache_contexts_manager service.
    $cacheContextsManager = $this->createMock(CacheContextsManager::class);
    $cacheContextsManager->method('assertValidTokens')->willReturn(TRUE);
    $container = new ContainerBuilder();
    $container->set('cache_contexts_manager', $cacheContextsManager);
    \Drupal::setContainer($container);

    $build = [
      '#cache' => [
        'contexts' => ['user.roles'],
        'tags' => ['node_list'],
        'max-age' => 3600,
      ],
      'child_element' => [
        '#cache' => [
          'contexts' => ['url.path'],
          'tags' => ['config:views.view.test'],
          'max-age' => 600,
        ],
      ],
      '#type' => 'container',
    ];

    $result = $this->invokeProtectedMethod(
      'extractCacheMetadataFromRenderArray',
      [$build]
    );

    $this->assertInstanceOf(CacheableMetadata::class, $result);
    $contexts = $result->getCacheContexts();
    $this->assertContains('user.roles', $contexts);
    $this->assertContains('url.path', $contexts);
    $tags = $result->getCacheTags();
    $this->assertContains('node_list', $tags);
    $this->assertContains('config:views.view.test', $tags);
    // Max-age should be the minimum (600).
    $this->assertEquals(600, $result->getCacheMaxAge());
  }

  /**
   * Tests buildCacheIssuesFile stats percentage calculation.
   *
   * @covers ::buildCacheIssuesFile
   */
  public function testBuildCacheIssuesFilePercentage(): void {
    $blocks = [
      [
        'id' => 'block_a',
        'label' => 'Block A',
        'plugin_id' => 'system_main_block',
        'plugin_type' => 'system',
        'region' => 'content',
        'theme' => 'olivero',
        'status' => TRUE,
        'has_cache_issue' => TRUE,
        'cache_max_age' => 0,
        'cache_tags' => ['tag1', 'tag2', 'tag3', 'tag4', 'tag5', 'tag6'],
        'cache_contexts' => ['user', 'url'],
      ],
      [
        'id' => 'block_b',
        'label' => 'Block B',
        'status' => TRUE,
        'has_cache_issue' => FALSE,
        'cache_max_age' => Cache::PERMANENT,
      ],
    ];
    $stats = ['enabled' => 2, 'no_cache' => 1];

    $result = $this->invokeProtectedMethod('buildCacheIssuesFile', [
      $blocks,
      $stats,
    ]);

    $this->assertEquals(50.0, $result['stats']['percentage']);
    $this->assertEquals(2, $result['stats']['total_enabled']);
    $this->assertEquals(1, $result['stats']['no_cache_count']);
  }

  /**
   * Tests buildDisabledBlocksFile percentage calculation.
   *
   * @covers ::buildDisabledBlocksFile
   */
  public function testBuildDisabledBlocksFilePercentage(): void {
    $blocks = [
      [
        'id' => 'dis_block',
        'label' => 'Disabled',
        'plugin_id' => 'system_main_block',
        'plugin_type' => 'system',
        'region' => 'content',
        'theme' => 'olivero',
        'status' => FALSE,
      ],
      [
        'id' => 'en_block',
        'label' => 'Enabled',
        'status' => TRUE,
      ],
    ];
    $stats = ['total' => 2, 'disabled' => 1];

    $result = $this->invokeProtectedMethod('buildDisabledBlocksFile', [
      $blocks,
      $stats,
    ]);

    $this->assertEquals(50.0, $result['stats']['percentage']);
    $this->assertEquals(2, $result['stats']['total']);
    $this->assertEquals(1, $result['stats']['disabled_count']);
  }

  /**
   * Tests buildCacheIssuesContent invokes callback with issue items.
   *
   * @covers ::buildCacheIssuesContent
   */
  public function testBuildCacheIssuesContentWithIssues(): void {
    $callbackExecuted = FALSE;
    $this->componentBuilder->method('buildIssueListFromResults')
      ->willReturnCallback(function (
        array $results,
        string $successMessage,
        callable $callback,
      ) use (&$callbackExecuted): array {
        // Execute the callback to cover buildCacheIssueItem.
        if (!empty($results)) {
          $callbackExecuted = TRUE;
          $callback($results[0], $this->componentBuilder);
        }
        return ['issues' => []];
      });

    $files = [
      'cache_issues' => [
        'results' => [
          [
            'severity' => 'warning',
            'code' => 'BLOCK_NO_CACHE',
            'message' => 'Block "Test" has no cache.',
            'details' => [
              'id' => 'test_block',
              'label' => 'Test',
              'plugin_id' => 'views_block:test',
              'plugin_type' => 'views_block',
              'region' => 'content',
              'theme' => 'olivero',
              'cache_contexts' => ['user'],
              'cache_tags' => [
                'tag1',
                'tag2',
                'tag3',
                'tag4',
                'tag5',
                'tag6',
              ],
            ],
          ],
        ],
        'stats' => [
          'total_enabled' => 5,
          'no_cache_count' => 1,
        ],
      ],
    ];

    $this->invokeProtectedMethod('buildCacheIssuesContent', [$files]);
    $this->assertTrue($callbackExecuted);
  }

  /**
   * Tests buildDisabledBlocksContent invokes callback with items.
   *
   * @covers ::buildDisabledBlocksContent
   */
  public function testBuildDisabledBlocksContentWithItems(): void {
    $callbackExecuted = FALSE;
    $this->componentBuilder->method('buildIssueListFromResults')
      ->willReturnCallback(function (
        array $results,
        string $successMessage,
        callable $callback,
      ) use (&$callbackExecuted): array {
        if (!empty($results)) {
          $callbackExecuted = TRUE;
          $callback($results[0], $this->componentBuilder);
        }
        return ['issues' => []];
      });

    $files = [
      'disabled_blocks' => [
        'results' => [
          [
            'severity' => 'warning',
            'code' => 'BLOCK_DISABLED',
            'message' => 'Block "Disabled" is disabled.',
            'details' => [
              'id' => 'disabled_block',
              'label' => 'Disabled',
              'plugin_id' => 'system_branding_block',
              'plugin_type' => 'system',
              'region' => 'header',
              'theme' => 'olivero',
            ],
          ],
        ],
        'stats' => [
          'total' => 5,
          'disabled_count' => 1,
        ],
      ],
    ];

    $this->invokeProtectedMethod('buildDisabledBlocksContent', [$files]);
    $this->assertTrue($callbackExecuted);
  }

  /**
   * Tests the cache issue item builds its description with the component.
   *
   * @covers ::buildCacheIssueItem
   * @covers ::buildCacheIssueDescription
   */
  public function testCacheIssueItemExplanationParts(): void {
    $captured = [];
    $this->componentBuilder->method('explanation')
      ->willReturnCallback(function (array $parts) use (&$captured): array {
        $captured = $parts;
        return ['#theme' => 'audit_explanation'];
      });

    $item = $this->invokeProtectedMethod('buildCacheIssueItem', [
      [
        'code' => 'BLOCK_NO_CACHE',
        'message' => 'No cache.',
        'details' => [
          'id' => 'my_block',
          'theme' => 'olivero',
          'region' => 'content',
          'plugin_type' => 'views',
          'cache_contexts' => [],
          'cache_tags' => ['a', 'b', 'c', 'd', 'e', 'f'],
        ],
      ],
    ]);

    $this->assertSame(['#theme' => 'audit_explanation'], $item['description']);
    $this->assertSame([
      'Theme:' => 'olivero',
      'Region:' => 'content',
      'Plugin type:' => 'views',
      'Cache contexts:' => 'none',
      'Cache tags:' => 'a, b, c, d, e... (+1)',
    ], $captured['details']);
    $this->assertStringStartsWith('Blocks with max-age: 0', (string) $captured['problem']);
    $this->assertSame('Possible causes and solutions:', (string) $captured[0]['label']);
    $this->assertCount(4, $captured[0]['details']);
    $this->assertSame('Custom blocks:', (string) $captured[0]['details'][3]['label']);
    $this->assertStringContainsString('<code>getCacheMaxAge()</code>', (string) $captured[0]['details'][3]['value']);
  }

  /**
   * Tests the disabled block item builds its description with the component.
   *
   * @covers ::buildDisabledBlockIssueItem
   * @covers ::buildDisabledBlockDescription
   */
  public function testDisabledBlockItemExplanationParts(): void {
    $captured = [];
    $this->componentBuilder->method('explanation')
      ->willReturnCallback(function (array $parts) use (&$captured): array {
        $captured = $parts;
        return ['#theme' => 'audit_explanation'];
      });

    $item = $this->invokeProtectedMethod('buildDisabledBlockIssueItem', [
      [
        'details' => [
          'id' => 'old_block',
          'theme' => 'claro',
          'region' => 'header',
          'plugin_type' => 'system',
        ],
      ],
    ]);

    $this->assertSame(['#theme' => 'audit_explanation'], $item['description']);
    $this->assertSame([
      'Theme:' => 'claro',
      'Region:' => 'header',
      'Plugin type:' => 'system',
    ], $captured['details']);
    $this->assertSame(['details', 'problem', 'recommendation', 0, 'note'], array_keys($captured));
    $this->assertSame('Solutions:', (string) $captured[0]['label']);
    $this->assertSame('Delete (recommended):', (string) $captured[0]['details'][0]['label']);
    $this->assertSame('Enable:', (string) $captured[0]['details'][1]['label']);
  }

  /**
   * Tests that block cache issue messages hold the label as plain text.
   *
   * Translated placeholders are escaped for HTML; the stored message must
   * keep the characters so it is escaped exactly once when rendered.
   *
   * @covers ::buildCacheIssuesFile
   */
  public function testBuildCacheIssuesFileMessageIsPlainText(): void {
    $blocks = [
      [
        'id' => 'block_special',
        'label' => 'Tom & "Jerry" \'s <b>',
        'plugin_id' => 'system_main_block',
        'plugin_type' => 'system',
        'region' => 'content',
        'theme' => 'olivero',
        'status' => TRUE,
        'has_cache_issue' => TRUE,
        'cache_max_age' => 0,
        'cache_tags' => [],
        'cache_contexts' => [],
      ],
    ];

    $result = $this->invokeProtectedMethod('buildCacheIssuesFile', [
      $blocks, ['enabled' => 1, 'no_cache' => 1],
    ]);

    $this->assertSame('Block "Tom & "Jerry" \'s <b>" has no cache configured (max-age: 0).', $result['results'][0]['message']);
  }

}
