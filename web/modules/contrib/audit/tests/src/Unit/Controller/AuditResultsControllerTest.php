<?php

declare(strict_types=1);

namespace Drupal\Tests\audit\Unit\Controller;

use Drupal\audit\AuditAnalyzerInterface;
use Drupal\audit\AuditAnalyzerPluginManager;
use Drupal\audit\Controller\AuditResultsController;
use Drupal\audit\Service\AuditComponentBuilder;
use Drupal\audit\Service\AuditRunner;
use Drupal\audit\Service\AuditScoreStorage;
use Drupal\Core\Config\Config;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Routing\UrlGeneratorInterface;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Unit tests for AuditResultsController.
 *
 * @coversDefaultClass \Drupal\audit\Controller\AuditResultsController
 * @group audit
 */
#[Group('audit')]
#[AllowMockObjectsWithoutExpectations]
class AuditResultsControllerTest extends UnitTestCase {

  /**
   * The controller under test.
   *
   * @var \Drupal\audit\Controller\AuditResultsController
   */
  protected $controller;

  /**
   * Mocked plugin manager.
   *
   * @var \Drupal\audit\AuditAnalyzerPluginManager&\PHPUnit\Framework\MockObject\MockObject
   */
  protected $pluginManager;

  /**
   * Mocked audit runner.
   *
   * @var \Drupal\audit\Service\AuditRunner&\PHPUnit\Framework\MockObject\MockObject
   */
  protected $runner;

  /**
   * Mocked component builder.
   *
   * @var \Drupal\audit\Service\AuditComponentBuilder&\PHPUnit\Framework\MockObject\MockObject
   */
  protected $componentBuilder;

  /**
   * Mocked date formatter.
   *
   * @var \Drupal\Core\Datetime\DateFormatterInterface&\PHPUnit\Framework\MockObject\MockObject
   */
  protected $dateFormatter;

  /**
   * Mocked score storage.
   *
   * @var \Drupal\audit\Service\AuditScoreStorage&\PHPUnit\Framework\MockObject\MockObject
   */
  protected $scoreStorage;

  /**
   * Mocked config factory.
   *
   * @var \Drupal\Core\Config\ConfigFactoryInterface&\PHPUnit\Framework\MockObject\MockObject
   */
  protected $configFactory;

  /**
   * Mocked config.
   *
   * @var \Drupal\Core\Config\Config&\PHPUnit\Framework\MockObject\MockObject
   */
  protected $config;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->pluginManager = $this->createMock(AuditAnalyzerPluginManager::class);
    $this->runner = $this->createMock(AuditRunner::class);
    $this->componentBuilder = $this->createMock(AuditComponentBuilder::class);
    $this->dateFormatter = $this->createMock(DateFormatterInterface::class);
    $this->scoreStorage = $this->createMock(AuditScoreStorage::class);
    $this->configFactory = $this->createMock(ConfigFactoryInterface::class);
    $this->config = $this->createMock(Config::class);

    $this->controller = new AuditResultsController(
      $this->pluginManager,
      $this->runner,
      $this->componentBuilder,
      $this->dateFormatter,
      $this->scoreStorage,
    );

    // Set up string translation.
    /** @var \Drupal\Core\StringTranslation\TranslationInterface $translationStub */
    $translationStub = $this->getStringTranslationStub();
    $this->controller->setStringTranslation($translationStub);

    // Set up config factory.
    $this->configFactory->method('get')->with('audit.settings')->willReturn($this->config);
    $this->setConfigFactory($this->configFactory);

    // Set up Drupal container with URL generator for Url::fromRoute() calls.
    $container = new ContainerBuilder();
    $urlGenerator = $this->createMock(UrlGeneratorInterface::class);
    $urlGenerator->method('generateFromRoute')->willReturn('/admin/reports/audit/settings');
    $container->set('url_generator', $urlGenerator);
    $container->set('config.factory', $this->configFactory);
    \Drupal::setContainer($container);
  }

  /**
   * Invokes a protected method on the controller.
   *
   * @param string $name
   *   The method name.
   * @param array<int, mixed> $args
   *   The method arguments.
   *
   * @return mixed
   *   The method return value.
   */
  protected function invokeMethod(string $name, array $args = []): mixed {
    $reflection = new \ReflectionClass($this->controller);
    $method = $reflection->getMethod($name);
    return $method->invokeArgs($this->controller, $args);
  }

  /**
   * Sets the config factory via reflection.
   *
   * @param \Drupal\Core\Config\ConfigFactoryInterface $config_factory
   *   The config factory.
   */
  protected function setConfigFactory(ConfigFactoryInterface $config_factory): void {
    $reflection = new \ReflectionClass($this->controller);
    $property = $reflection->getProperty('configFactory');
    $property->setValue($this->controller, $config_factory);
  }

  /**
   * Tests list() when no analyzers are available.
   *
   * @covers ::list
   */
  public function testListWithNoAnalyzers(): void {
    $this->pluginManager->method('getDefinitions')->willReturn([]);
    $this->config->method('get')->with('druscan.enabled')->willReturn(TRUE);

    $result = $this->controller->list();

    $this->assertArrayHasKey('empty', $result);
    $this->assertArrayNotHasKey('analyzers', $result);
    $this->assertStringContainsString('No audit analyzers are available', (string) $result['empty']['#markup']);
  }

  /**
   * Tests list() renders table with analyzer data.
   *
   * @covers ::list
   */
  public function testListWithAnalyzers(): void {
    $definitions = [
      'analyzer1' => [
        'id' => 'analyzer1',
        'label' => 'Analyzer One',
        'description' => 'First analyzer description',
        'menu_title' => 'First Analyzer',
      ],
      'analyzer2' => [
        'id' => 'analyzer2',
        'label' => 'Analyzer Two',
        'description' => 'Second analyzer description',
      ],
    ];

    $storedScores = [
      'analyzer1' => [
        'total_score' => 85,
        'timestamp' => 1234567890,
        'errors' => 0,
        'warnings' => 2,
        'notices' => 1,
      ],
    ];

    $this->pluginManager->method('getDefinitions')->willReturn($definitions);
    $this->runner->method('getAllStoredScores')->willReturn($storedScores);
    $this->config->method('get')->with('druscan.enabled')->willReturn(TRUE);
    $this->scoreStorage->method('getProjectScore')->willReturn(NULL);

    $this->componentBuilder->method('score')
      ->willReturn(['#type' => 'container', '#attributes' => ['class' => ['score']]]);

    $this->dateFormatter->method('format')
      ->willReturn('01/01/2024 - 00:00');

    $result = $this->controller->list();

    $this->assertArrayHasKey('analyzers', $result);
    $this->assertArrayHasKey('actions', $result);
    $this->assertEquals('table', $result['analyzers']['#type']);
    $this->assertCount(2, $result['analyzers']['#rows']);

    // Check first analyzer row has correct structure.
    $this->assertArrayHasKey('analyzer1', $result['analyzers']['#rows']);
    $row = $result['analyzers']['#rows']['analyzer1'];
    $this->assertArrayHasKey('analyzer', $row);
    $this->assertArrayHasKey('status', $row);
    $this->assertArrayHasKey('summary', $row);
    $this->assertArrayHasKey('last_run', $row);
    $this->assertArrayHasKey('operations', $row);
  }

  /**
   * Tests detail() with valid analyzer ID.
   *
   * @covers ::detail
   */
  public function testDetailWithValidAnalyzer(): void {
    $definitions = [
      'test_analyzer' => [
        'id' => 'test_analyzer',
        'label' => 'Test Analyzer',
        'description' => 'Test description',
      ],
    ];

    $analysisResults = [
      'audit_id' => 'test_analyzer',
      'status' => 'completed',
      'metadata' => [
        'timestamp' => '2024-01-01 12:00:00',
      ],
    ];

    $mockPlugin = $this->createMock(AuditAnalyzerInterface::class);
    $mockPlugin->method('buildDetailedResults')->willReturn([
      '#type' => 'container',
      '#attributes' => ['class' => ['results']],
    ]);

    $this->pluginManager->method('getDefinitions')->willReturn($definitions);
    $this->pluginManager->method('createInstance')->with('test_analyzer')->willReturn($mockPlugin);
    $this->config->method('get')->with('druscan.enabled')->willReturn(TRUE);
    $this->runner->method('runAnalyzer')
      ->with('test_analyzer', TRUE)
      ->willReturn($analysisResults);

    $result = $this->controller->detail('test_analyzer');

    $this->assertArrayHasKey('header', $result);
    $this->assertArrayHasKey('#attached', $result);
    $this->assertArrayHasKey('#cache', $result);
    $this->assertEquals(0, $result['#cache']['max-age']);
  }

  /**
   * Tests detail() with invalid analyzer ID.
   *
   * @covers ::detail
   */
  public function testDetailWithInvalidAnalyzer(): void {
    $this->pluginManager->method('getDefinitions')->willReturn([]);
    $this->config->method('get')->with('druscan.enabled')->willReturn(TRUE);

    $this->expectException(NotFoundHttpException::class);
    $this->controller->detail('nonexistent');
  }

  /**
   * Tests buildStatusCell() with valid score data.
   *
   * @covers ::buildStatusCell
   */
  public function testBuildStatusCellWithScore(): void {
    $scoreData = [
      'total_score' => 85,
      'factors' => [],
    ];

    $expectedScoreRender = ['#type' => 'container', '#attributes' => ['class' => ['score-85']]];
    $this->componentBuilder->method('score')
      ->with(85, '', 'small')
      ->willReturn($expectedScoreRender);

    $result = $this->invokeMethod('buildStatusCell', [$scoreData]);

    $this->assertEquals($expectedScoreRender, $result);
  }

  /**
   * Tests buildStatusCell() returns placeholder when no score data.
   *
   * @param array<string, int>|null $scoreData
   *   Score data array or null.
   *
   * @covers ::buildStatusCell
   * @dataProvider emptyScoreDataProvider
   */
  #[DataProvider('emptyScoreDataProvider')]
  public function testBuildStatusCellWithoutScore(?array $scoreData): void {
    $result = $this->invokeMethod('buildStatusCell', [$scoreData]);

    $this->assertArrayHasKey('#markup', $result);
    $this->assertStringContainsString('audit-no-scores', (string) $result['#markup']);
  }

  /**
   * Data provider for empty score data test.
   *
   * @return array<string, array{0: array<string, int>|null}>
   *   Test cases.
   */
  public static function emptyScoreDataProvider(): array {
    return [
      'null score data' => [NULL],
      'missing total_score' => [['timestamp' => 1234567890]],
    ];
  }

  /**
   * Tests buildOperations() returns correct structure.
   *
   * @covers ::buildOperations
   */
  public function testBuildOperations(): void {
    $result = $this->invokeMethod('buildOperations', ['test_analyzer']);

    $this->assertArrayHasKey('#type', $result);
    $this->assertEquals('operations', $result['#type']);
    $this->assertArrayHasKey('#links', $result);
    $this->assertArrayHasKey('view', $result['#links']);
    $this->assertEquals('Run & View', $result['#links']['view']['title']);
  }

  /**
   * Tests buildLastRunText() formats date when timestamp exists.
   *
   * @covers ::buildLastRunText
   */
  public function testBuildLastRunTextWithTimestamp(): void {
    $scoreData = [
    // 2024-01-01 00:00:00
      'timestamp' => 1704067200,
    ];

    $this->dateFormatter->method('format')
      ->with(1704067200, 'custom', 'd/m/Y - H:i')
      ->willReturn('01/01/2024 - 00:00');

    $result = $this->invokeMethod('buildLastRunText', [$scoreData]);

    $this->assertEquals('01/01/2024 - 00:00', $result);
  }

  /**
   * Tests buildLastRunText() returns dash when no timestamp.
   *
   * @param array<string, int>|null $scoreData
   *   Score data array or null.
   *
   * @covers ::buildLastRunText
   * @dataProvider emptyLastRunDataProvider
   */
  #[DataProvider('emptyLastRunDataProvider')]
  public function testBuildLastRunTextWithoutTimestamp(?array $scoreData): void {
    $result = $this->invokeMethod('buildLastRunText', [$scoreData]);

    $this->assertEquals('-', $result);
  }

  /**
   * Data provider for empty last run data test.
   *
   * @return array<string, array{0: array<string, int>|null}>
   *   Test cases.
   */
  public static function emptyLastRunDataProvider(): array {
    return [
      'null score data' => [NULL],
      'empty score data' => [[]],
      'empty timestamp' => [['timestamp' => 0]],
    ];
  }

  /**
   * Tests buildSummaryText() when no score data.
   *
   * @covers ::buildSummaryText
   */
  public function testBuildSummaryTextWithNoData(): void {
    $result = $this->invokeMethod('buildSummaryText', [NULL]);

    $this->assertArrayHasKey('#type', $result);
    $this->assertEquals('inline_template', $result['#type']);
    $this->assertStringContainsString('audit-no-data', $result['#template']);
  }

  /**
   * Tests buildSummaryText() when no issues found.
   *
   * @covers ::buildSummaryText
   */
  public function testBuildSummaryTextWithNoIssues(): void {
    $scoreData = [
      'errors' => 0,
      'warnings' => 0,
      'notices' => 0,
    ];

    $result = $this->invokeMethod('buildSummaryText', [$scoreData]);

    $this->assertArrayHasKey('#type', $result);
    $this->assertEquals('inline_template', $result['#type']);
    $this->assertStringContainsString('audit-summary-badge--ok', $result['#template']);
  }

  /**
   * Tests buildSummaryText() with errors, warnings, and notices.
   *
   * @covers ::buildSummaryText
   */
  public function testBuildSummaryTextWithIssues(): void {
    $scoreData = [
      'errors' => 2,
      'warnings' => 5,
      'notices' => 3,
    ];

    $result = $this->invokeMethod('buildSummaryText', [$scoreData]);

    $this->assertArrayHasKey('#type', $result);
    $this->assertEquals('container', $result['#type']);
    $this->assertArrayHasKey('errors', $result);
    $this->assertArrayHasKey('warnings', $result);
    $this->assertArrayHasKey('notices', $result);
  }

  /**
   * Tests buildDruscanBanner() returns banner when DruScan is disabled.
   *
   * @covers ::buildDruscanBanner
   */
  public function testBuildDruscanBannerWhenDisabled(): void {
    $this->config->method('get')->with('druscan.enabled')->willReturn(FALSE);

    $result = $this->invokeMethod('buildDruscanBanner', []);

    $this->assertNotNull($result);
    $this->assertArrayHasKey('#theme', $result);
    $this->assertEquals('audit_druscan_banner', $result['#theme']);
    $this->assertArrayHasKey('#settings_url', $result);
    $this->assertArrayHasKey('#druscan_url', $result);
  }

  /**
   * Tests buildDruscanBanner() returns NULL when DruScan is enabled.
   *
   * @covers ::buildDruscanBanner
   */
  public function testBuildDruscanBannerWhenEnabled(): void {
    $this->config->method('get')->with('druscan.enabled')->willReturn(TRUE);

    $result = $this->invokeMethod('buildDruscanBanner', []);

    $this->assertNull($result);
  }

  /**
   * Tests detailTitle() returns label when analyzer exists.
   *
   * @covers ::detailTitle
   */
  public function testDetailTitleWithValidAnalyzer(): void {
    $definitions = [
      'test_analyzer' => [
        'id' => 'test_analyzer',
        'label' => 'Test Analyzer Label',
      ],
    ];

    $this->pluginManager->method('getDefinitions')->willReturn($definitions);

    $result = $this->controller->detailTitle('test_analyzer');

    $this->assertEquals('Test Analyzer Label', $result);
  }

  /**
   * Tests detailTitle() returns ID when analyzer not found.
   *
   * @covers ::detailTitle
   */
  public function testDetailTitleWithInvalidAnalyzer(): void {
    $this->pluginManager->method('getDefinitions')->willReturn([]);

    $result = $this->controller->detailTitle('nonexistent');

    $this->assertEquals('nonexistent', $result);
  }

  /**
   * Tests buildAnalyzerCell() returns correct structure.
   *
   * @covers ::buildAnalyzerCell
   */
  public function testBuildAnalyzerCell(): void {
    $title = 'Test Analyzer';
    $description = 'Test Description';
    $scoreData = [
      'factors' => [
        'factor1' => ['score' => 90, 'label' => 'Factor 1'],
      ],
    ];

    $this->componentBuilder->method('score')
      ->willReturn(['#type' => 'container']);

    $result = $this->invokeMethod('buildAnalyzerCell', [$title, $description, $scoreData]);

    $this->assertArrayHasKey('#type', $result);
    $this->assertEquals('container', $result['#type']);
    $this->assertArrayHasKey('info', $result);
  }

  /**
   * Tests list() includes DruScan banner when integration disabled.
   *
   * @covers ::list
   * @covers ::buildDruscanBanner
   */
  public function testListIncludesDruscanBannerWhenDisabled(): void {
    $definitions = [
      'analyzer1' => [
        'id' => 'analyzer1',
        'label' => 'Analyzer One',
        'menu_title' => 'First Analyzer',
      ],
    ];

    $this->pluginManager->method('getDefinitions')->willReturn($definitions);
    $this->runner->method('getAllStoredScores')->willReturn([]);
    $this->config->method('get')->with('druscan.enabled')->willReturn(FALSE);
    $this->scoreStorage->method('getProjectScore')->willReturn(NULL);
    $this->componentBuilder->method('score')
      ->willReturn(['#type' => 'container']);
    $this->dateFormatter->method('format')->willReturn('-');

    $result = $this->controller->list();

    $this->assertArrayHasKey('druscan_banner', $result);
  }

  /**
   * Tests list() omits DruScan banner when integration enabled.
   *
   * @covers ::list
   * @covers ::buildDruscanBanner
   */
  public function testListOmitsDruscanBannerWhenEnabled(): void {
    $definitions = [
      'analyzer1' => [
        'id' => 'analyzer1',
        'label' => 'Analyzer One',
        'menu_title' => 'First Analyzer',
      ],
    ];

    $this->pluginManager->method('getDefinitions')->willReturn($definitions);
    $this->runner->method('getAllStoredScores')->willReturn([]);
    $this->config->method('get')->with('druscan.enabled')->willReturn(TRUE);
    $this->scoreStorage->method('getProjectScore')->willReturn(NULL);
    $this->componentBuilder->method('score')
      ->willReturn(['#type' => 'container']);
    $this->dateFormatter->method('format')->willReturn('-');

    $result = $this->controller->list();

    $this->assertArrayNotHasKey('druscan_banner', $result);
  }

  /**
   * Tests detail() includes error message when analysis fails.
   *
   * @covers ::detail
   */
  public function testDetailWithFailedAnalysis(): void {
    $definitions = [
      'test_analyzer' => [
        'id' => 'test_analyzer',
        'label' => 'Test Analyzer',
        'description' => 'Test description',
      ],
    ];

    $this->pluginManager->method('getDefinitions')->willReturn($definitions);
    $this->config->method('get')->with('druscan.enabled')->willReturn(TRUE);
    $this->runner->method('runAnalyzer')
      ->with('test_analyzer', TRUE)
      ->willReturn(NULL);

    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'status_messages']);

    $result = $this->controller->detail('test_analyzer');

    $this->assertArrayHasKey('error', $result);
  }

  /**
   * Tests runAll method exists and is callable.
   *
   * The runAll() method uses batch_set() and batch_process() which are
   * procedural Drupal functions that cannot be mocked in unit tests.
   * We verify the method exists and its signature is correct.
   *
   * @covers ::runAll
   */
  public function testRunAllMethodExists(): void {
    // @phpstan-ignore function.alreadyNarrowedType
    $this->assertTrue(method_exists($this->controller, 'runAll'));

    $reflection = new \ReflectionMethod($this->controller, 'runAll');
    $this->assertTrue($reflection->isPublic());
    $returnType = $reflection->getReturnType();
    $this->assertNotNull($returnType);
    // @phpstan-ignore method.notFound
    $this->assertStringContainsString('RedirectResponse', $returnType->getName());
    $this->assertCount(0, $reflection->getParameters());
  }

  /**
   * Tests runAll fetches plugin definitions.
   *
   * @covers ::runAll
   */
  public function testRunAllFetchesPluginDefinitions(): void {
    $definitions = [
      'status' => [
        'id' => 'status',
        'label' => 'Status',
        'menu_title' => 'Status',
      ],
      'security' => [
        'id' => 'security',
        'label' => 'Security',
        'menu_title' => 'Security',
      ],
    ];

    $this->pluginManager->expects($this->once())
      ->method('getDefinitions')
      ->willReturn($definitions);

    // runAll() calls batch_set() which is a global function.
    // We verify the method requests definitions and expect a fatal
    // from batch_set() since it's not available in unit test context.
    try {
      $this->controller->runAll();
    }
    catch (\Error $e) {
      // Expected: batch_set() or batch_process() not available.
      $this->assertStringContainsString('batch', strtolower($e->getMessage()));
      return;
    }

    // If we get here, batch functions were somehow available.
    // @phpstan-ignore method.alreadyNarrowedType
    $this->assertTrue(TRUE);
  }

  /**
   * Tests buildAnalyzerDetailedResults() delegates to plugin.
   *
   * @covers ::buildAnalyzerDetailedResults
   */
  public function testBuildAnalyzerDetailedResultsDelegatesToPlugin(): void {
    $data = [
      '_files' => ['section1' => ['results' => []]],
      'score' => ['factors' => []],
    ];

    $expectedRender = [
      '#type' => 'container',
      '#attributes' => ['class' => ['detailed-results']],
    ];

    $mockPlugin = $this->createMock(AuditAnalyzerInterface::class);
    $mockPlugin->expects($this->once())
      ->method('buildDetailedResults')
      ->with($data)
      ->willReturn($expectedRender);

    $this->pluginManager->method('createInstance')
      ->with('test_analyzer')
      ->willReturn($mockPlugin);

    $result = $this->invokeMethod('buildAnalyzerDetailedResults', [
      'test_analyzer',
      $data,
    ]);

    $this->assertEquals($expectedRender, $result);
  }

  /**
   * Tests buildAnalyzerDetailedResults() returns empty on exception.
   *
   * @covers ::buildAnalyzerDetailedResults
   */
  public function testBuildAnalyzerDetailedResultsReturnsEmptyOnException(): void {
    $this->pluginManager->method('createInstance')
      ->with('nonexistent')
      ->willThrowException(new \Exception('Plugin not found'));

    $result = $this->invokeMethod('buildAnalyzerDetailedResults', [
      'nonexistent',
      ['_files' => [], 'score' => []],
    ]);

    $this->assertIsArray($result);
    $this->assertEmpty($result);
  }

  /**
   * Tests buildAnalyzerDetailedResults() with empty data array.
   *
   * @covers ::buildAnalyzerDetailedResults
   */
  public function testBuildAnalyzerDetailedResultsWithEmptyData(): void {
    $mockPlugin = $this->createMock(AuditAnalyzerInterface::class);
    $mockPlugin->method('buildDetailedResults')
      ->with([])
      ->willReturn([]);

    $this->pluginManager->method('createInstance')
      ->with('empty_analyzer')
      ->willReturn($mockPlugin);

    $result = $this->invokeMethod('buildAnalyzerDetailedResults', [
      'empty_analyzer',
      [],
    ]);

    $this->assertIsArray($result);
    $this->assertEmpty($result);
  }

  /**
   * Tests buildDetailHeader() with timestamp and description.
   *
   * @covers ::buildDetailHeader
   */
  public function testBuildDetailHeaderWithTimestampAndDescription(): void {
    $definition = [
      'id' => 'test_analyzer',
      'label' => 'Test Analyzer',
      'description' => 'Analyzes test data.',
    ];

    $results = [
      'metadata' => [
        'timestamp' => '2024-06-15 10:30:00',
      ],
    ];

    $this->dateFormatter->method('format')
      ->willReturn('15/06/2024 - 10:30:00');

    $result = $this->invokeMethod('buildDetailHeader', [
      $definition,
      $results,
    ]);

    $this->assertArrayHasKey('#type', $result);
    $this->assertEquals('container', $result['#type']);
    $this->assertContains(
      'audit-detail-header',
      $result['#attributes']['class']
    );
    $this->assertArrayHasKey('last_run', $result);
    $this->assertArrayHasKey('description', $result);
    $this->assertStringContainsString(
      'Analyzes test data.',
      (string) $result['description']['#markup']
    );
  }

  /**
   * Tests buildDetailHeader() with null results.
   *
   * @covers ::buildDetailHeader
   */
  public function testBuildDetailHeaderWithNullResults(): void {
    $definition = [
      'id' => 'test_analyzer',
      'label' => 'Test Analyzer',
      'description' => 'Some description.',
    ];

    $result = $this->invokeMethod('buildDetailHeader', [
      $definition,
      NULL,
    ]);

    $this->assertArrayHasKey('#type', $result);
    $this->assertEquals('container', $result['#type']);
    $this->assertArrayNotHasKey('last_run', $result);
    $this->assertArrayHasKey('description', $result);
  }

  /**
   * Tests buildDetailHeader() without description.
   *
   * @covers ::buildDetailHeader
   */
  public function testBuildDetailHeaderWithoutDescription(): void {
    $definition = [
      'id' => 'test_analyzer',
      'label' => 'Test Analyzer',
    ];

    $results = [
      'metadata' => [
        'timestamp' => '2024-01-01 00:00:00',
      ],
    ];

    $this->dateFormatter->method('format')
      ->willReturn('01/01/2024 - 00:00:00');

    $result = $this->invokeMethod('buildDetailHeader', [
      $definition,
      $results,
    ]);

    $this->assertArrayHasKey('last_run', $result);
    $this->assertArrayNotHasKey('description', $result);
  }

  /**
   * Tests buildDetailHeader() without timestamp in metadata.
   *
   * @covers ::buildDetailHeader
   */
  public function testBuildDetailHeaderWithEmptyTimestamp(): void {
    $definition = [
      'id' => 'test_analyzer',
      'label' => 'Test Analyzer',
      'description' => 'Desc.',
    ];

    $results = [
      'metadata' => [],
    ];

    $result = $this->invokeMethod('buildDetailHeader', [
      $definition,
      $results,
    ]);

    $this->assertArrayNotHasKey('last_run', $result);
    $this->assertArrayHasKey('description', $result);
  }

  /**
   * Tests buildScoresCell() with null score data.
   *
   * @covers ::buildScoresCell
   */
  public function testBuildScoresCellWithNullData(): void {
    $result = $this->invokeMethod('buildScoresCell', [NULL]);

    $this->assertArrayHasKey('#markup', $result);
    $this->assertStringContainsString('audit-no-scores', (string) $result['#markup']);
  }

  /**
   * Tests buildScoresCell() with empty factors.
   *
   * @covers ::buildScoresCell
   */
  public function testBuildScoresCellWithEmptyFactors(): void {
    $scoreData = [
      'total_score' => 90,
      'factors' => [],
    ];

    $result = $this->invokeMethod('buildScoresCell', [$scoreData]);

    $this->assertArrayHasKey('#markup', $result);
    $this->assertStringContainsString('audit-no-scores', (string) $result['#markup']);
  }

  /**
   * Tests buildScoresCell() with no factors key.
   *
   * @covers ::buildScoresCell
   */
  public function testBuildScoresCellWithNoFactorsKey(): void {
    $scoreData = [
      'total_score' => 80,
    ];

    $result = $this->invokeMethod('buildScoresCell', [$scoreData]);

    $this->assertArrayHasKey('#markup', $result);
    $this->assertStringContainsString('audit-no-scores', (string) $result['#markup']);
  }

  /**
   * Tests buildScoresCell() with multiple factors.
   *
   * @covers ::buildScoresCell
   */
  public function testBuildScoresCellWithFactors(): void {
    $scoreData = [
      'total_score' => 85,
      'factors' => [
        'performance' => [
          'score' => 90,
          'label' => 'Performance',
          'description' => 'Performance score',
        ],
        'security' => [
          'score' => 80,
          'label' => 'Security',
          'description' => 'Security score',
        ],
      ],
    ];

    $scoreRender = ['#type' => 'container', '#attributes' => ['class' => ['mini-score']]];
    $this->componentBuilder->method('score')
      ->willReturn($scoreRender);

    $result = $this->invokeMethod('buildScoresCell', [$scoreData]);

    $this->assertArrayHasKey('#type', $result);
    $this->assertEquals('container', $result['#type']);
    $this->assertContains(
      'audit-scores-list',
      $result['#attributes']['class']
    );
    $this->assertArrayHasKey('performance', $result);
    $this->assertArrayHasKey('security', $result);

    // Verify each factor has the score circle.
    $this->assertArrayHasKey('circle', $result['performance']);
    $this->assertArrayHasKey('circle', $result['security']);
  }

  /**
   * Tests buildScoresCell() factor without label uses ID.
   *
   * @covers ::buildScoresCell
   */
  public function testBuildScoresCellFactorWithoutLabel(): void {
    $scoreData = [
      'factors' => [
        'unlabeled' => [
          'score' => 70,
        ],
      ],
    ];

    $this->componentBuilder->method('score')
      ->willReturn(['#type' => 'container']);

    $result = $this->invokeMethod('buildScoresCell', [$scoreData]);

    $this->assertArrayHasKey('unlabeled', $result);
    // The title attribute should use the factor_id as label.
    $title = $result['unlabeled']['#attributes']['title'];
    $this->assertStringStartsWith('unlabeled', $title);
  }

  /**
   * Tests buildScoresCell() factor without score defaults to 0.
   *
   * @covers ::buildScoresCell
   */
  public function testBuildScoresCellFactorWithoutScore(): void {
    $scoreData = [
      'factors' => [
        'missing_score' => [
          'label' => 'Missing Score',
        ],
      ],
    ];

    $this->componentBuilder->expects($this->once())
      ->method('score')
      ->with(0, '', 'mini')
      ->willReturn(['#type' => 'container']);

    $result = $this->invokeMethod('buildScoresCell', [$scoreData]);

    $this->assertArrayHasKey('missing_score', $result);
  }

  /**
   * Tests create() factory method returns properly configured instance.
   *
   * @covers ::create
   */
  public function testCreate(): void {
    $container = new ContainerBuilder();

    $container->set('plugin.manager.audit_analyzer', $this->pluginManager);
    $container->set('audit.runner', $this->runner);
    $container->set('audit.component_builder', $this->componentBuilder);
    $container->set('date.formatter', $this->dateFormatter);
    $container->set('audit.score_storage', $this->scoreStorage);

    $controller = AuditResultsController::create($container);

    $this->assertInstanceOf(AuditResultsController::class, $controller);
  }

  /**
   * Tests trustedCallbacks() returns expected method names.
   *
   * @covers ::trustedCallbacks
   */
  public function testTrustedCallbacks(): void {
    $callbacks = AuditResultsController::trustedCallbacks();

    // @phpstan-ignore method.alreadyNarrowedType
    $this->assertIsArray($callbacks);
    $this->assertContains('runAnalyzerBatch', $callbacks);
    $this->assertContains('batchFinished', $callbacks);
    $this->assertCount(2, $callbacks);
  }

}
