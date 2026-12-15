<?php

declare(strict_types=1);

namespace Drupal\Tests\audit_cron\Unit\Plugin\AuditAnalyzer;

use Drupal\audit\Service\AuditComponentBuilder;
use Drupal\audit_cron\Plugin\AuditAnalyzer\CronAnalyzer;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\Extension\Extension;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Queue\QueueFactory;
use Drupal\Core\Queue\QueueInterface;
use Drupal\Core\Queue\QueueWorkerManagerInterface;
use Drupal\Core\State\StateInterface;
use Drupal\Tests\UnitTestCase;
use Drupal\Tests\audit\Unit\AnalyzerReflectionTrait;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Core\Datetime\DateFormatterInterface;

/**
 * Unit tests for CronAnalyzer plugin.
 *
 * Tests the analysis of cron execution status, queue workers,
 * and hook_cron implementations.
 *
 * @coversDefaultClass \Drupal\audit_cron\Plugin\AuditAnalyzer\CronAnalyzer
 * @group audit
 */
#[Group('audit')]
#[AllowMockObjectsWithoutExpectations]
class CronAnalyzerTest extends UnitTestCase {

  use AnalyzerReflectionTrait;

  /**
   * The mocked module handler.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\Core\Extension\ModuleHandlerInterface
   */
  protected $moduleHandler;

  /**
   * The mocked state service.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\Core\State\StateInterface
   */
  protected $state;

  /**
   * The mocked queue worker manager.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\Core\Queue\QueueWorkerManagerInterface
   */
  protected $queueWorkerManager;

  /**
   * The mocked queue factory.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\Core\Queue\QueueFactory
   */
  protected $queueFactory;

  /**
   * The mocked config factory.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\Core\Config\ConfigFactoryInterface
   */
  protected $configFactory;

  /**
   * The mocked time service.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\Component\Datetime\TimeInterface
   */
  protected $time;

  /**
   * The mocked component builder.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject&\Drupal\audit\Service\AuditComponentBuilder
   */
  protected $componentBuilder;

  /**
   * The analyzer under test.
   *
   * @var \Drupal\audit_cron\Plugin\AuditAnalyzer\CronAnalyzer
   */
  protected $analyzer;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->moduleHandler = $this->createMock(ModuleHandlerInterface::class);
    $this->state = $this->createMock(StateInterface::class);
    $this->queueWorkerManager = $this->createMock(QueueWorkerManagerInterface::class);
    $this->queueFactory = $this->createMock(QueueFactory::class);
    $this->configFactory = $this->createMock(ConfigFactoryInterface::class);
    $this->time = $this->createMock(TimeInterface::class);
    $this->componentBuilder = $this->createMock(AuditComponentBuilder::class);

    $plugin_definition = [
      'id' => 'cron',
      'label' => 'Cron Analyzer',
      'description' => 'Analyzes hook_cron implementations, queue workers, and cron execution status.',
      'menu_title' => 'Cron',
      'output_directory' => 'cron',
      'weight' => 2,
    ];

    $this->analyzer = new CronAnalyzer(
      [],
      'cron',
      $plugin_definition,
    );

    // Inject dependencies via reflection.
    $this->setProtectedProperty('moduleHandler', $this->moduleHandler);
    $this->setProtectedProperty('state', $this->state);
    $this->setProtectedProperty('queueWorkerManager', $this->queueWorkerManager);
    $this->setProtectedProperty('queueFactory', $this->queueFactory);
    $this->setProtectedProperty('configFactory', $this->configFactory);
    $this->setProtectedProperty('time', $this->time);
    $date_formatter = $this->createMock(DateFormatterInterface::class);
    $date_formatter->method('format')
      ->willReturnCallback(static fn (int $timestamp, string $type = 'medium', string $format = ''): string => date($format, $timestamp));
    $this->setProtectedProperty('dateFormatter', $date_formatter);
    $this->setProtectedProperty('ui', $this->componentBuilder);

    // Set up string translation using UnitTestCase helper.
    /** @var \Drupal\Core\StringTranslation\TranslationInterface $stringTranslation */
    $stringTranslation = $this->getStringTranslationStub();
    $this->analyzer->setStringTranslation($stringTranslation);
  }

  /**
   * Sets up the config factory with given settings values.
   *
   * @param array<string, mixed> $values
   *   Configuration key-value pairs.
   */
  protected function setUpCronConfig(array $values = []): void {
    $config = $this->createMock(ImmutableConfig::class);
    $config->method('get')
      ->willReturnCallback(fn(string $key) => $values[$key] ?? NULL);

    $this->configFactory->method('get')
      ->with('audit_cron.settings')
      ->willReturn($config);
  }

  /**
   * Creates a mock Extension object for module info.
   *
   * @param string $path
   *   The module path.
   *
   * @return \PHPUnit\Framework\MockObject\MockObject
   *   The mock extension.
   */
  protected function createMockExtension(string $path): object {
    $extension = $this->createMock(Extension::class);
    $extension->method('getPath')
      ->willReturn($path);
    return $extension;
  }

  /**
   * Creates a mock QueueInterface.
   *
   * @param int $itemCount
   *   The number of items in the queue.
   *
   * @return \PHPUnit\Framework\MockObject\MockObject&\Drupal\Core\Queue\QueueInterface
   *   The mocked queue.
   */
  protected function createMockQueue(int $itemCount): object {
    $queue = $this->createMock(QueueInterface::class);
    $queue->method('numberOfItems')
      ->willReturn($itemCount);
    return $queue;
  }

  /**
   * Tests analyze returns correct structure.
   *
   * @covers ::analyze
   */
  public function testAnalyzeReturnsCorrectStructure(): void {
    $this->setUpCronConfig();

    // Set up empty hook_cron implementations.
    $this->moduleHandler->method('invokeAllWith')
      ->willReturnCallback(function ($hook, $callback) {
        // Do nothing - no implementations.
      });

    // Set up state for cron never run.
    $this->state->method('get')
      ->willReturnCallback(function ($key, $default = NULL) {
        return match ($key) {
          'system.cron_last' => 0,
          'system.cron_key' => '',
          default => $default,
        };
      });

    // Set up time.
    $this->time->method('getRequestTime')
      ->willReturn(1700000000);

    // Set up empty queue workers.
    $this->queueWorkerManager->method('getDefinitions')
      ->willReturn([]);

    $result = $this->analyzer->analyze();

    $this->assertArrayHasKey('_files', $result);
    $this->assertArrayHasKey('score', $result);
    $this->assertArrayHasKey('config', $result);

    // Verify _files structure.
    $this->assertArrayHasKey('hook_cron', $result['_files']);
    $this->assertArrayHasKey('queue_workers', $result['_files']);
    $this->assertArrayHasKey('status', $result['_files']);

    // Verify score structure.
    $this->assertArrayHasKey('factors', $result['score']);
    $factors = $result['score']['factors'];
    $this->assertArrayHasKey('cron_execution', $factors);
    $this->assertArrayHasKey('queue_health', $factors);
  }

  /**
   * Tests analyze hook_cron with no implementations.
   *
   * @covers ::analyze
   * @covers ::analyzeHookCron
   */
  public function testAnalyzeHookCronWithNoImplementations(): void {
    $this->setUpCronConfig();

    // No implementations.
    $this->moduleHandler->method('invokeAllWith')
      ->willReturnCallback(function ($hook, $callback) {
        // Do nothing.
      });

    $result = $this->invokeProtectedMethod('analyzeHookCron');

    $this->assertArrayHasKey('results', $result);
    $this->assertArrayHasKey('summary', $result);
    $this->assertArrayHasKey('stats', $result);

    // Should have info message about no implementations.
    $this->assertNotEmpty($result['results']);
    $this->assertEquals(0, $result['summary']['errors']);
    $this->assertEquals(0, $result['summary']['warnings']);
    $this->assertEquals(0, $result['summary']['notices']);

    // Stats should all be zero.
    $this->assertEquals(0, $result['stats']['total']);
    $this->assertEquals(0, $result['stats']['core']);
    $this->assertEquals(0, $result['stats']['contrib']);
    $this->assertEquals(0, $result['stats']['custom']);
  }

  /**
   * Tests analyze cron status when cron has never run.
   *
   * @covers ::analyze
   * @covers ::analyzeCronStatus
   */
  public function testAnalyzeCronStatusNeverRun(): void {
    $this->setUpCronConfig();

    // Cron has never run.
    $this->state->method('get')
      ->willReturnCallback(function ($key, $default = NULL) {
        return match ($key) {
          'system.cron_last' => 0,
          'system.cron_key' => '',
          default => $default,
        };
      });

    $this->time->method('getRequestTime')
      ->willReturn(1700000000);

    $result = $this->invokeProtectedMethod('analyzeCronStatus', [['cron_stale_hours' => 24]]);

    $this->assertArrayHasKey('results', $result);
    $this->assertArrayHasKey('summary', $result);
    $this->assertArrayHasKey('stats', $result);

    // Should have error for never run.
    $this->assertEquals(1, $result['summary']['errors']);
    $this->assertEquals(0, $result['summary']['warnings']);

    // Stats should reflect never run.
    $this->assertTrue($result['stats']['never_run']);
    $this->assertEquals(0, $result['stats']['last_run']);
    $this->assertNull($result['stats']['last_run_formatted']);
  }

  /**
   * Tests analyze cron status when cron is stale.
   *
   * @covers ::analyze
   * @covers ::analyzeCronStatus
   */
  public function testAnalyzeCronStatusStale(): void {
    $this->setUpCronConfig();

    $now = 1700000000;
    $stale_hours = 24;
    // Cron ran 48 hours ago (stale).
    $cron_last = $now - (48 * 3600);

    $this->state->method('get')
      ->willReturnCallback(function ($key, $default = NULL) use ($cron_last) {
        return match ($key) {
          'system.cron_last' => $cron_last,
          'system.cron_key' => 'some-key',
          default => $default,
        };
      });

    $this->time->method('getRequestTime')
      ->willReturn($now);

    $result = $this->invokeProtectedMethod('analyzeCronStatus', [['cron_stale_hours' => $stale_hours]]);

    // Should have error for stale cron.
    $this->assertEquals(1, $result['summary']['errors']);
    $this->assertEquals(0, $result['summary']['warnings']);

    // Stats should reflect stale status.
    $this->assertTrue($result['stats']['is_stale']);
    $this->assertFalse($result['stats']['never_run']);
    $this->assertGreaterThan($stale_hours, $result['stats']['hours_since']);
  }

  /**
   * Tests analyze cron status when cron is running normally.
   *
   * @covers ::analyze
   * @covers ::analyzeCronStatus
   */
  public function testAnalyzeCronStatusRunning(): void {
    $this->setUpCronConfig();

    $now = 1700000000;
    $stale_hours = 24;
    // Cron ran 2 hours ago (healthy).
    $cron_last = $now - (2 * 3600);

    $this->state->method('get')
      ->willReturnCallback(function ($key, $default = NULL) use ($cron_last) {
        return match ($key) {
          'system.cron_last' => $cron_last,
          'system.cron_key' => 'some-key',
          default => $default,
        };
      });

    $this->time->method('getRequestTime')
      ->willReturn($now);

    $result = $this->invokeProtectedMethod('analyzeCronStatus', [['cron_stale_hours' => $stale_hours]]);

    // Should be healthy (no errors, no warnings).
    $this->assertEquals(0, $result['summary']['errors']);
    $this->assertEquals(0, $result['summary']['warnings']);

    // Stats should reflect healthy status.
    $this->assertFalse($result['stats']['is_stale']);
    $this->assertFalse($result['stats']['never_run']);
    $this->assertLessThanOrEqual($stale_hours, $result['stats']['hours_since']);
    $this->assertEquals($cron_last, $result['stats']['last_run']);
  }

  /**
   * Tests analyze queue workers when no workers exist.
   *
   * @covers ::analyze
   * @covers ::analyzeQueueWorkers
   */
  public function testAnalyzeQueueWorkersEmpty(): void {
    $this->setUpCronConfig();

    // No queue workers defined.
    $this->queueWorkerManager->method('getDefinitions')
      ->willReturn([]);

    $result = $this->invokeProtectedMethod('analyzeQueueWorkers', [['queue_warning_threshold' => 100]]);

    $this->assertArrayHasKey('results', $result);
    $this->assertArrayHasKey('summary', $result);
    $this->assertArrayHasKey('stats', $result);

    // Should have info about no workers.
    $this->assertNotEmpty($result['results']);
    $this->assertEquals(0, $result['summary']['errors']);
    $this->assertEquals(0, $result['summary']['warnings']);

    // Stats should be empty.
    $this->assertEquals(0, $result['stats']['total']);
    $this->assertEquals(0, $result['stats']['with_backlog']);
    $this->assertEquals(0, $result['stats']['total_items']);
  }

  /**
   * Tests analyze queue workers with backlog.
   *
   * @covers ::analyze
   * @covers ::analyzeQueueWorkers
   * @covers ::analyzeSingleQueueWorker
   */
  public function testAnalyzeQueueWorkersWithBacklog(): void {
    $this->setUpCronConfig();

    $threshold = 100;

    // Define some queue workers.
    $definitions = [
      'queue_worker_1' => [
        'title' => 'Worker 1',
        'provider' => 'module1',
        'cron' => ['time' => 30],
      ],
      'queue_worker_2' => [
        'title' => 'Worker 2',
        'provider' => 'module2',
      ],
    ];

    $this->queueWorkerManager->method('getDefinitions')
      ->willReturn($definitions);

    // Queue 1 has 150 items (exceeds threshold).
    $queue1 = $this->createMockQueue(150);
    // Queue 2 has 50 items (healthy).
    $queue2 = $this->createMockQueue(50);

    $this->queueFactory->method('get')
      ->willReturnCallback(function ($name) use ($queue1, $queue2) {
        return match ($name) {
          'queue_worker_1' => $queue1,
          'queue_worker_2' => $queue2,
          default => $this->createMockQueue(0),
        };
      });

    $result = $this->invokeProtectedMethod('analyzeQueueWorkers', [['queue_warning_threshold' => $threshold]]);

    // Should have warning for backlog.
    $this->assertEquals(0, $result['summary']['errors']);
    $this->assertEquals(1, $result['summary']['warnings']);

    // Stats should reflect backlog.
    $this->assertEquals(2, $result['stats']['total']);
    $this->assertEquals(1, $result['stats']['with_backlog']);
    // 150 + 50
    $this->assertEquals(200, $result['stats']['total_items']);
    $this->assertEquals($threshold, $result['stats']['threshold']);

    // Check results structure.
    $this->assertCount(2, $result['results']);
  }

  /**
   * Tests calculate scores when cron has never run.
   *
   * @covers ::calculateScores
   * @covers ::calculateCronExecutionFactor
   */
  public function testCalculateScoresWithCronNeverRun(): void {
    $cron_status_results = [
      'stats' => [
        'never_run' => TRUE,
        'is_stale' => FALSE,
        'last_run' => 0,
      ],
    ];

    $queue_workers_results = [
      'stats' => [
        'with_backlog' => 0,
        'total' => 2,
      ],
    ];

    $config = ['cron_stale_hours' => 24];

    $result = $this->invokeProtectedMethod('calculateScores', [
      $queue_workers_results,
      $cron_status_results,
      $config,
    ]);

    $factors = $result['factors'];

    // Cron execution should be 0 when never run.
    $this->assertEquals(0, $factors['cron_execution']['score']);
    $this->assertEquals(50, $factors['cron_execution']['weight']);

    // Queue health should be 100 (no backlog).
    $this->assertEquals(100, $factors['queue_health']['score']);
    $this->assertEquals(50, $factors['queue_health']['weight']);
  }

  /**
   * Tests calculate scores when cron is stale.
   *
   * @covers ::calculateScores
   * @covers ::calculateCronExecutionFactor
   */
  public function testCalculateScoresWithStaleCron(): void {
    $cron_status_results = [
      'stats' => [
        'never_run' => FALSE,
        'is_stale' => TRUE,
        'last_run' => 1699500000,
        'hours_since' => 48,
      ],
    ];

    $queue_workers_results = [
      'stats' => [
        'with_backlog' => 0,
        'total' => 2,
      ],
    ];

    $config = ['cron_stale_hours' => 24];

    $result = $this->invokeProtectedMethod('calculateScores', [
      $queue_workers_results,
      $cron_status_results,
      $config,
    ]);

    $factors = $result['factors'];

    // Cron execution should be 30 when stale.
    $this->assertEquals(30, $factors['cron_execution']['score']);
    $this->assertStringContainsString('not run', $factors['cron_execution']['description']);

    // Queue health should still be 100.
    $this->assertEquals(100, $factors['queue_health']['score']);
  }

  /**
   * Tests calculate scores with healthy queues.
   *
   * @covers ::calculateScores
   * @covers ::calculateQueueHealthFactor
   */
  public function testCalculateScoresWithHealthyQueues(): void {
    $cron_status_results = [
      'stats' => [
        'never_run' => FALSE,
        'is_stale' => FALSE,
        'last_run' => 1699980000,
        'hours_since' => 2,
      ],
    ];

    $queue_workers_results = [
      'stats' => [
        'with_backlog' => 0,
        'total' => 5,
        'total_items' => 25,
      ],
    ];

    $config = ['cron_stale_hours' => 24];

    $result = $this->invokeProtectedMethod('calculateScores', [
      $queue_workers_results,
      $cron_status_results,
      $config,
    ]);

    $factors = $result['factors'];

    // Cron execution should be 100 (running normally).
    $this->assertEquals(100, $factors['cron_execution']['score']);

    // Queue health should be 100 (no queues with backlog).
    $this->assertEquals(100, $factors['queue_health']['score']);
    $this->assertStringContainsString('within acceptable limits', $factors['queue_health']['description']);
  }

  /**
   * Tests getAuditChecks returns expected structure.
   *
   * @covers ::getAuditChecks
   */
  public function testGetAuditChecksStructure(): void {
    $checks = $this->analyzer->getAuditChecks();

    $expected_keys = [
      'status',
      'queue_workers',
      'hook_cron',
    ];

    foreach ($expected_keys as $key) {
      $this->assertArrayHasKey($key, $checks, "Missing check: $key");
      $this->assertArrayHasKey('label', $checks[$key]);
      $this->assertArrayHasKey('description', $checks[$key]);
      $this->assertArrayHasKey('file_key', $checks[$key]);
    }

    // Status and queue_workers affect score.
    $this->assertTrue($checks['status']['affects_score']);
    $this->assertTrue($checks['queue_workers']['affects_score']);
    $this->assertEquals('cron_execution', $checks['status']['score_factor_key']);
    $this->assertEquals('queue_health', $checks['queue_workers']['score_factor_key']);

    // Hook_cron is informational only.
    $this->assertFalse($checks['hook_cron']['affects_score']);
  }

  /**
   * Tests buildCheckContent for cron status.
   *
   * @covers ::buildCheckContent
   * @covers ::buildCronStatusContent
   * @covers ::buildCronStatusMessage
   * @covers ::buildCronInfoTable
   */
  public function testBuildCheckContentCronStatus(): void {
    // Set up UI mocks.
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'status_message']);
    $this->componentBuilder->method('header')
      ->willReturn(['#type' => 'table_header']);
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);
    $this->componentBuilder->method('icon')
      ->willReturn('✓');

    $data = [
      '_files' => [
        'status' => [
          'stats' => [
            'never_run' => FALSE,
            'is_stale' => FALSE,
            'last_run' => 1699980000,
            'last_run_formatted' => '2023-11-14 20:00:00',
            'hours_since' => 2,
            'has_cron_key' => TRUE,
          ],
        ],
      ],
      'config' => [
        'cron_stale_hours' => 24,
        'queue_warning_threshold' => 100,
      ],
    ];

    $result = $this->analyzer->buildCheckContent('status', $data);

    $this->assertArrayHasKey('message', $result);
    $this->assertArrayHasKey('info_table', $result);
  }

  /**
   * Tests buildCheckContent for queue workers.
   *
   * @covers ::buildCheckContent
   * @covers ::buildQueueWorkersContent
   * @covers ::buildQueueSummaryMessage
   * @covers ::buildQueueWorkersTable
   * @covers ::buildQueueWorkerRow
   */
  public function testBuildCheckContentQueueWorkers(): void {
    // Set up UI mocks.
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'status_message']);
    $this->componentBuilder->method('header')
      ->willReturn(['#type' => 'table_header']);
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'table_row']);
    $this->componentBuilder->method('cell')
      ->willReturn(['#type' => 'table_cell']);
    $this->componentBuilder->method('badge')
      ->willReturn("badge");
    $this->componentBuilder->method('number')
      ->willReturn("number");

    $data = [
      '_files' => [
        'queue_workers' => [
          'stats' => [
            'total' => 2,
            'total_items' => 50,
            'with_backlog' => 0,
            'threshold' => 100,
          ],
          'results' => [
            [
              'severity' => 'info',
              'code' => 'QUEUE_WORKER',
              'message' => 'Queue worker queue1',
              'details' => [
                'id' => 'queue1',
                'label' => 'Worker 1',
                'provider' => 'module1',
                'items_count' => 30,
                'time_limit' => 0,
                'has_cron_config' => FALSE,
                'module_type' => 'contrib',
              ],
            ],
            [
              'severity' => 'info',
              'code' => 'QUEUE_WORKER',
              'message' => 'Queue worker queue2',
              'details' => [
                'id' => 'queue2',
                'label' => 'Worker 2',
                'provider' => 'module2',
                'items_count' => 20,
                'time_limit' => 30,
                'has_cron_config' => TRUE,
                'module_type' => 'core',
              ],
            ],
          ],
        ],
      ],
      'config' => [
        'cron_stale_hours' => 24,
        'queue_warning_threshold' => 100,
      ],
    ];

    $result = $this->analyzer->buildCheckContent('queue_workers', $data);

    $this->assertArrayHasKey('summary', $result);
    $this->assertArrayHasKey('table', $result);
  }

  /**
   * Tests buildCheckContent for hook_cron.
   *
   * @covers ::buildCheckContent
   * @covers ::buildHookCronContent
   * @covers ::groupHookCronByType
   * @covers ::buildGroupedModuleTables
   * @covers ::buildModuleTable
   */
  public function testBuildCheckContentHookCron(): void {
    // Set up UI mocks.
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'status_message']);
    $this->componentBuilder->method('header')
      ->willReturn(['#type' => 'table_header']);
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);
    $this->componentBuilder->method('cell')
      ->willReturn(['#type' => 'table_cell']);
    $this->componentBuilder->method('section')
      ->willReturn(['#type' => 'section']);

    $data = [
      '_files' => [
        'hook_cron' => [
          'stats' => [
            'total' => 3,
            'core' => 2,
            'contrib' => 0,
            'custom' => 1,
          ],
          'results' => [
            [
              'severity' => 'info',
              'code' => 'HOOK_CRON',
              'message' => 'Module system implements hook_cron',
              'details' => [
                'module' => 'system',
                'hook' => 'system_cron',
                'path' => 'core/modules/system',
                'type' => 'core',
              ],
            ],
            [
              'severity' => 'info',
              'code' => 'HOOK_CRON',
              'message' => 'Module views implements hook_cron',
              'details' => [
                'module' => 'views',
                'hook' => 'views_cron',
                'path' => 'core/modules/views',
                'type' => 'core',
              ],
            ],
            [
              'severity' => 'info',
              'code' => 'HOOK_CRON',
              'message' => 'Module custom_module implements hook_cron',
              'details' => [
                'module' => 'custom_module',
                'hook' => 'custom_module_cron',
                'path' => 'modules/custom/custom_module',
                'type' => 'custom',
              ],
            ],
          ],
        ],
      ],
      'config' => [
        'cron_stale_hours' => 24,
        'queue_warning_threshold' => 100,
      ],
    ];

    $result = $this->analyzer->buildCheckContent('hook_cron', $data);

    $this->assertArrayHasKey('summary', $result);
    // Should have sections for core and custom.
    $this->assertArrayHasKey('core', $result);
    $this->assertArrayHasKey('custom', $result);
  }

  /**
   * @covers ::buildConfigurationForm
   */
  public function testBuildConfigurationFormReturnsExpectedFields(): void {
    $form = $this->analyzer->buildConfigurationForm([]);
    $this->assertArrayHasKey('cron_stale_hours', $form);
    $this->assertArrayHasKey('queue_warning_threshold', $form);
    $this->assertEquals('number', $form['cron_stale_hours']['#type']);
    $this->assertEquals('number', $form['queue_warning_threshold']['#type']);
    $this->assertEquals(24, $form['cron_stale_hours']['#default_value']);
    $this->assertEquals(100, $form['queue_warning_threshold']['#default_value']);
  }

  /**
   * @covers ::buildConfigurationForm
   */
  public function testBuildConfigurationFormUsesProvidedConfig(): void {
    $config = [
      'cron_stale_hours' => 48,
      'queue_warning_threshold' => 200,
    ];
    $form = $this->analyzer->buildConfigurationForm($config);
    $this->assertEquals(48, $form['cron_stale_hours']['#default_value']);
    $this->assertEquals(200, $form['queue_warning_threshold']['#default_value']);
  }

  /**
   * @covers ::checkRequirements
   */
  public function testCheckRequirementsReturnsEmptyArray(): void {
    $result = $this->analyzer->checkRequirements();
    $this->assertEmpty($result);
  }

  /**
   * Tests categorizeModule returns 'core' for core modules.
   *
   * @covers ::categorizeModule
   */
  public function testCategorizeModuleCore(): void {
    $extension = $this->createMockExtension('core/modules/system');
    $this->moduleHandler->method('getModule')
      ->with('system')
      ->willReturn($extension);

    $result = $this->invokeProtectedMethod('categorizeModule', ['system']);
    $this->assertEquals('core', $result);
  }

  /**
   * Tests categorizeModule returns 'contrib' for contributed modules.
   *
   * @covers ::categorizeModule
   */
  public function testCategorizeModuleContrib(): void {
    $extension = $this->createMockExtension('modules/contrib/views_bulk_operations');
    $this->moduleHandler->method('getModule')
      ->with('views_bulk_operations')
      ->willReturn($extension);

    $result = $this->invokeProtectedMethod('categorizeModule', ['views_bulk_operations']);
    $this->assertEquals('contrib', $result);
  }

  /**
   * Tests categorizeModule returns 'custom' for custom modules.
   *
   * @covers ::categorizeModule
   */
  public function testCategorizeModuleCustom(): void {
    $extension = $this->createMockExtension('modules/custom/my_module');
    $this->moduleHandler->method('getModule')
      ->with('my_module')
      ->willReturn($extension);

    $result = $this->invokeProtectedMethod('categorizeModule', ['my_module']);
    $this->assertEquals('custom', $result);
  }

  /**
   * Tests categorizeModule returns 'unknown' for empty module name.
   *
   * @covers ::categorizeModule
   */
  public function testCategorizeModuleEmpty(): void {
    $result = $this->invokeProtectedMethod('categorizeModule', ['']);
    $this->assertEquals('unknown', $result);
  }

  /**
   * Tests categorizeModule returns 'contrib' as default for unknown paths.
   *
   * @covers ::categorizeModule
   */
  public function testCategorizeModuleDefaultContrib(): void {
    $extension = $this->createMockExtension('sites/all/modules/some_module');
    $this->moduleHandler->method('getModule')
      ->with('some_module')
      ->willReturn($extension);

    $result = $this->invokeProtectedMethod('categorizeModule', ['some_module']);
    $this->assertEquals('contrib', $result);
  }

  /**
   * Tests getAnalyzerConfig returns configured values.
   *
   * @covers ::getAnalyzerConfig
   */
  public function testGetAnalyzerConfigReturnsConfiguredValues(): void {
    $this->setUpCronConfig([
      'cron_stale_hours' => 48,
      'queue_warning_threshold' => 500,
    ]);

    $result = $this->invokeProtectedMethod('getAnalyzerConfig');

    $this->assertIsArray($result);
    $this->assertEquals(48, $result['cron_stale_hours']);
    $this->assertEquals(500, $result['queue_warning_threshold']);
  }

  /**
   * Tests getAnalyzerConfig returns defaults when config is null.
   *
   * @covers ::getAnalyzerConfig
   */
  public function testGetAnalyzerConfigReturnsDefaults(): void {
    $this->setUpCronConfig([]);

    $result = $this->invokeProtectedMethod('getAnalyzerConfig');

    $this->assertIsArray($result);
    $this->assertEquals(24, $result['cron_stale_hours']);
    $this->assertEquals(100, $result['queue_warning_threshold']);
  }

  /**
   * Tests getProviderBadgeVariant for core modules.
   *
   * @covers ::getProviderBadgeVariant
   */
  public function testGetProviderBadgeVariantCore(): void {
    $result = $this->invokeProtectedMethod('getProviderBadgeVariant', ['core']);
    $this->assertEquals('info', $result);
  }

  /**
   * Tests getProviderBadgeVariant for custom modules.
   *
   * @covers ::getProviderBadgeVariant
   */
  public function testGetProviderBadgeVariantCustom(): void {
    $result = $this->invokeProtectedMethod('getProviderBadgeVariant', ['custom']);
    $this->assertEquals('success', $result);
  }

  /**
   * Tests getProviderBadgeVariant for contrib modules.
   *
   * @covers ::getProviderBadgeVariant
   */
  public function testGetProviderBadgeVariantContrib(): void {
    $result = $this->invokeProtectedMethod('getProviderBadgeVariant', ['contrib']);
    $this->assertEquals('neutral', $result);
  }

  /**
   * Tests getProviderBadgeVariant for unknown module type.
   *
   * @covers ::getProviderBadgeVariant
   */
  public function testGetProviderBadgeVariantUnknown(): void {
    $result = $this->invokeProtectedMethod('getProviderBadgeVariant', ['unknown']);
    $this->assertEquals('neutral', $result);
  }

  /**
   * Tests buildCronStatusMessage for never run case.
   *
   * @covers ::buildCronStatusMessage
   */
  public function testBuildCronStatusMessageNeverRun(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'status_message']);

    $stats = [
      'never_run' => TRUE,
      'is_stale' => FALSE,
    ];

    $result = $this->invokeProtectedMethod('buildCronStatusMessage', [$stats, 24]);

    $this->assertArrayHasKey('#type', $result);
  }

  /**
   * Tests buildCronStatusMessage for stale case.
   *
   * @covers ::buildCronStatusMessage
   */
  public function testBuildCronStatusMessageStale(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'status_message']);

    $stats = [
      'never_run' => FALSE,
      'is_stale' => TRUE,
      'hours_since' => 48,
      'last_run_formatted' => '2023-11-14 20:00:00',
    ];

    $result = $this->invokeProtectedMethod('buildCronStatusMessage', [$stats, 24]);

    $this->assertArrayHasKey('#type', $result);
  }

  /**
   * Tests buildCronInfoTable with null hours.
   *
   * @covers ::buildCronInfoTable
   */
  public function testBuildCronInfoTableWithNullHours(): void {
    $this->componentBuilder->method('header')
      ->willReturn(['#type' => 'table_header']);
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);
    $this->componentBuilder->method('icon')
      ->willReturn('✓');

    $stats = [
      'hours_since' => NULL,
      'has_cron_key' => TRUE,
      'last_run_formatted' => NULL,
    ];

    $result = $this->invokeProtectedMethod('buildCronInfoTable', [$stats, 24]);

    $this->assertArrayHasKey('#type', $result);
  }

  /**
   * Tests buildCronInfoTable with no cron key.
   *
   * @covers ::buildCronInfoTable
   */
  public function testBuildCronInfoTableNoCronKey(): void {
    $this->componentBuilder->method('header')
      ->willReturn(['#type' => 'table_header']);
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);
    $this->componentBuilder->method('icon')
      ->willReturn('✓');

    $stats = [
      'hours_since' => 2,
      'has_cron_key' => FALSE,
      'last_run_formatted' => '2023-11-14 20:00:00',
    ];

    $result = $this->invokeProtectedMethod('buildCronInfoTable', [$stats, 24]);

    $this->assertArrayHasKey('#type', $result);
  }

  /**
   * Tests buildCronInfoTable with disabled threshold.
   *
   * @covers ::buildCronInfoTable
   */
  public function testBuildCronInfoTableDisabledThreshold(): void {
    $this->componentBuilder->method('header')
      ->willReturn(['#type' => 'table_header']);
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);
    $this->componentBuilder->method('icon')
      ->willReturn('✓');

    $stats = [
      'hours_since' => 2,
      'has_cron_key' => TRUE,
      'last_run_formatted' => '2023-11-14 20:00:00',
    ];

    $result = $this->invokeProtectedMethod('buildCronInfoTable', [$stats, 0]);

    $this->assertArrayHasKey('#type', $result);
  }

  /**
   * Tests buildHookCronContent with no implementations.
   *
   * @covers ::buildHookCronContent
   */
  public function testBuildHookCronContentEmpty(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'status_message']);

    $hook_cron_data = [
      'stats' => [
        'total' => 0,
        'core' => 0,
        'contrib' => 0,
        'custom' => 0,
      ],
      'results' => [],
    ];

    $result = $this->invokeProtectedMethod('buildHookCronContent', [$hook_cron_data]);

    $this->assertArrayHasKey('message', $result);
  }

  /**
   * Tests buildQueueWorkersContent with no workers.
   *
   * @covers ::buildQueueWorkersContent
   */
  public function testBuildQueueWorkersContentEmpty(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'status_message']);

    $queue_data = [
      'stats' => [
        'total' => 0,
        'total_items' => 0,
        'with_backlog' => 0,
      ],
      'results' => [],
    ];
    $config = ['queue_warning_threshold' => 100];

    $result = $this->invokeProtectedMethod('buildQueueWorkersContent', [$queue_data, $config]);

    $this->assertArrayHasKey('message', $result);
  }

  /**
   * Tests appendBacklogWarning when there is backlog.
   *
   * @covers ::appendBacklogWarning
   */
  public function testAppendBacklogWarningWithBacklog(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'status_message']);

    $content = ['existing' => ['#type' => 'item']];
    $stats = ['with_backlog' => 2];
    $queue_threshold = 100;

    $result = $this->invokeProtectedMethod('appendBacklogWarning', [$content, $stats, $queue_threshold]);

    $this->assertArrayHasKey('existing', $result);
    $this->assertArrayHasKey('warning', $result);
  }

  /**
   * Tests appendBacklogWarning when there is no backlog.
   *
   * @covers ::appendBacklogWarning
   */
  public function testAppendBacklogWarningNoBacklog(): void {
    $content = ['existing' => ['#type' => 'item']];
    $stats = ['with_backlog' => 0];
    $queue_threshold = 100;

    $result = $this->invokeProtectedMethod('appendBacklogWarning', [$content, $stats, $queue_threshold]);

    $this->assertArrayHasKey('existing', $result);
    $this->assertArrayNotHasKey('warning', $result);
  }

  /**
   * Tests buildQueueSummaryMessage with disabled threshold.
   *
   * @covers ::buildQueueSummaryMessage
   */
  public function testBuildQueueSummaryMessageDisabledThreshold(): void {
    $this->componentBuilder->method('message')
      ->willReturn(['#type' => 'status_message']);

    $stats = [
      'total' => 2,
      'total_items' => 50,
    ];
    $queue_threshold = 0;

    $result = $this->invokeProtectedMethod('buildQueueSummaryMessage', [$stats, $queue_threshold]);

    $this->assertArrayHasKey('#type', $result);
  }

  /**
   * Tests formatTimeLimit with time limit.
   *
   * @covers ::formatTimeLimit
   */
  public function testFormatTimeLimitWithLimit(): void {
    $result = $this->invokeProtectedMethod('formatTimeLimit', [30]);
    $this->assertEquals('30s', $result);
  }

  /**
   * Tests formatTimeLimit without time limit.
   *
   * @covers ::formatTimeLimit
   */
  public function testFormatTimeLimitWithoutLimit(): void {
    $result = $this->invokeProtectedMethod('formatTimeLimit', [0]);
    $this->assertEquals('-', $result);
  }

  /**
   * Tests buildQueueWorkerRow with warning.
   *
   * @covers ::buildQueueWorkerRow
   */
  public function testBuildQueueWorkerRowWithWarning(): void {
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'table_row']);
    $this->componentBuilder->method('cell')
      ->willReturn(['#type' => 'table_cell']);
    $this->componentBuilder->method('badge')
      ->willReturn('badge');
    $this->componentBuilder->method('number')
      ->willReturn('number');

    $item = [
      'severity' => 'warning',
      'code' => 'QUEUE_BACKLOG',
      'message' => 'Queue has backlog',
      'details' => [
        'id' => 'queue1',
        'label' => 'Worker 1',
        'provider' => 'module1',
        'items_count' => 150,
        'time_limit' => 30,
        'module_type' => 'contrib',
      ],
    ];
    $queue_threshold = 100;

    $result = $this->invokeProtectedMethod('buildQueueWorkerRow', [$item, $queue_threshold]);

    $this->assertArrayHasKey('#type', $result);
  }

  /**
   * Tests buildQueueWorkerRow without warning.
   *
   * @covers ::buildQueueWorkerRow
   */
  public function testBuildQueueWorkerRowWithoutWarning(): void {
    $this->componentBuilder->method('row')
      ->willReturn(['#type' => 'table_row']);
    $this->componentBuilder->method('cell')
      ->willReturn(['#type' => 'table_cell']);
    $this->componentBuilder->method('badge')
      ->willReturn('badge');

    $item = [
      'severity' => 'info',
      'code' => 'QUEUE_WORKER',
      'message' => 'Queue worker',
      'details' => [
        'id' => 'queue1',
        'label' => 'Worker 1',
        'provider' => 'module1',
        'items_count' => 50,
        'time_limit' => 0,
        'module_type' => 'core',
      ],
    ];
    $queue_threshold = 100;

    $result = $this->invokeProtectedMethod('buildQueueWorkerRow', [$item, $queue_threshold]);

    $this->assertArrayHasKey('#type', $result);
  }

  /**
   * Tests buildQueueMessage with warning.
   *
   * @covers ::buildQueueMessage
   */
  public function testBuildQueueMessageWithWarning(): void {
    $result = $this->invokeProtectedMethod('buildQueueMessage', [
      'queue_worker_1',
      150,
      100,
      TRUE,
    ]);

    $this->assertStringContainsString('150', $result);
    $this->assertStringContainsString('100', $result);
  }

  /**
   * Tests buildQueueMessage without warning.
   *
   * @covers ::buildQueueMessage
   */
  public function testBuildQueueMessageWithoutWarning(): void {
    $result = $this->invokeProtectedMethod('buildQueueMessage', [
      'queue_worker_1',
      50,
      100,
      FALSE,
    ]);

    $this->assertStringContainsString('queue_worker_1', $result);
  }

  /**
   * Tests calculateQueueHealthFactor with backlog.
   *
   * @covers ::calculateQueueHealthFactor
   */
  public function testCalculateQueueHealthFactorWithBacklog(): void {
    $queue_workers_results = [
      'stats' => [
        'with_backlog' => 2,
        'total' => 5,
      ],
    ];

    $result = $this->invokeProtectedMethod('calculateQueueHealthFactor', [$queue_workers_results]);

    // 100 - (2 * 15) = 70
    $this->assertEquals(70, $result['score']);
    $this->assertEquals(50, $result['weight']);
    $this->assertStringContainsString('2', $result['description']);
  }

  /**
   * Tests buildQueueStats.
   *
   * @covers ::buildQueueStats
   */
  public function testBuildQueueStats(): void {
    $definitions = [
      'queue1' => ['title' => 'Queue 1'],
      'queue2' => ['title' => 'Queue 2'],
    ];

    $queue1 = $this->createMockQueue(50);
    $queue2 = $this->createMockQueue(30);

    $this->queueFactory->method('get')
      ->willReturnCallback(function ($name) use ($queue1, $queue2) {
        return match ($name) {
          'queue1' => $queue1,
          'queue2' => $queue2,
          default => $this->createMockQueue(0),
        };
      });

    $result = $this->invokeProtectedMethod('buildQueueStats', [
      $definitions,
      1,
      100,
    ]);

    $this->assertEquals(2, $result['total']);
    $this->assertEquals(1, $result['with_backlog']);
    // 50 + 30
    $this->assertEquals(80, $result['total_items']);
    $this->assertEquals(100, $result['threshold']);
  }

  /**
   * Tests extractQueueWorkerDetails.
   *
   * @covers ::extractQueueWorkerDetails
   */
  public function testExtractQueueWorkerDetails(): void {
    $item = [
      'details' => [
        'id' => 'queue1',
        'label' => 'Worker 1',
        'provider' => 'module1',
        'module_type' => 'contrib',
        'items_count' => 50,
        'time_limit' => 30,
      ],
    ];

    $result = $this->invokeProtectedMethod('extractQueueWorkerDetails', [$item]);

    $this->assertEquals('queue1', $result['id']);
    $this->assertEquals('Worker 1', $result['label']);
    $this->assertEquals('module1', $result['provider']);
    $this->assertEquals('contrib', $result['module_type']);
    $this->assertEquals(50, $result['items_count']);
    $this->assertEquals(30, $result['time_limit']);
  }

  /**
   * Tests extractQueueWorkerDetails with empty item.
   *
   * @covers ::extractQueueWorkerDetails
   */
  public function testExtractQueueWorkerDetailsEmpty(): void {
    $item = [];

    $result = $this->invokeProtectedMethod('extractQueueWorkerDetails', [$item]);

    $this->assertEquals('', $result['id']);
    $this->assertEquals('', $result['label']);
    $this->assertEquals('', $result['provider']);
    $this->assertEquals('', $result['module_type']);
    $this->assertEquals(0, $result['items_count']);
    $this->assertEquals(0, $result['time_limit']);
  }

  /**
   * Tests buildQueueIdCell.
   *
   * @covers ::buildQueueIdCell
   */
  public function testBuildQueueIdCell(): void {
    $this->componentBuilder->method('cell')
      ->willReturn(['#type' => 'table_cell']);

    $result = $this->invokeProtectedMethod('buildQueueIdCell', ['queue_worker_1']);

    $this->assertArrayHasKey('#type', $result);
  }

  /**
   * Tests buildPendingItemsCell with warning.
   *
   * @covers ::buildPendingItemsCell
   */
  public function testBuildPendingItemsCellWithWarning(): void {
    $this->componentBuilder->method('number')
      ->willReturn('warning_number');
    $this->componentBuilder->method('cell')
      ->willReturn(['#type' => 'table_cell']);

    $result = $this->invokeProtectedMethod('buildPendingItemsCell', [150, TRUE, 100]);

    $this->assertArrayHasKey('#type', $result);
  }

  /**
   * Tests buildPendingItemsCell without warning.
   *
   * @covers ::buildPendingItemsCell
   */
  public function testBuildPendingItemsCellWithoutWarning(): void {
    $this->componentBuilder->method('cell')
      ->willReturn(['#type' => 'table_cell']);

    $result = $this->invokeProtectedMethod('buildPendingItemsCell', [50, FALSE, 100]);

    $this->assertArrayHasKey('#type', $result);
  }

  /**
   * Tests groupHookCronByType.
   *
   * @covers ::groupHookCronByType
   */
  public function testGroupHookCronByType(): void {
    $results = [
      [
        'code' => 'HOOK_CRON',
        'details' => ['type' => 'core'],
      ],
      [
        'code' => 'HOOK_CRON',
        'details' => ['type' => 'contrib'],
      ],
      [
        'code' => 'HOOK_CRON',
        'details' => ['type' => 'custom'],
      ],
      [
        'code' => 'NO_HOOK_CRON',
        'details' => [],
      ],
    ];

    $result = $this->invokeProtectedMethod('groupHookCronByType', [$results]);

    $this->assertCount(1, $result['core']);
    $this->assertCount(1, $result['contrib']);
    $this->assertCount(1, $result['custom']);
  }

  /**
   * Tests buildGroupedModuleTables with empty groups.
   *
   * @covers ::buildGroupedModuleTables
   */
  public function testBuildGroupedModuleTablesWithEmptyGroups(): void {
    $by_type = [
      'core' => [],
      'contrib' => [],
      'custom' => [],
    ];

    $result = $this->invokeProtectedMethod('buildGroupedModuleTables', [$by_type]);

    $this->assertEmpty($result);
  }

  /**
   * Tests buildGroupedModuleTables with some empty groups.
   *
   * @covers ::buildGroupedModuleTables
   */
  public function testBuildGroupedModuleTablesPartial(): void {
    $this->componentBuilder->method('header')
      ->willReturn(['#type' => 'table_header']);
    $this->componentBuilder->method('table')
      ->willReturn(['#type' => 'table']);
    $this->componentBuilder->method('cell')
      ->willReturn(['#type' => 'table_cell']);
    $this->componentBuilder->method('section')
      ->willReturn(['#type' => 'section']);

    $by_type = [
      'core' => [
        [
          'code' => 'HOOK_CRON',
          'details' => [
            'module' => 'system',
            'hook' => 'system_cron',
            'path' => 'core/modules/system',
            'type' => 'core',
          ],
        ],
      ],
      'contrib' => [],
      'custom' => [],
    ];

    $result = $this->invokeProtectedMethod('buildGroupedModuleTables', [$by_type]);

    $this->assertArrayHasKey('core', $result);
    $this->assertArrayNotHasKey('contrib', $result);
    $this->assertArrayNotHasKey('custom', $result);
  }

  /**
   * Tests that queue messages are stored as plain text, escaped only once.
   *
   * @covers ::buildQueueMessage
   */
  public function testQueueMessageIsPlainText(): void {
    $id = 'a & "b" <c> \'d\'';
    $this->assertSame(
      'Queue a & "b" <c> \'d\' has 10 pending items (threshold: 5)',
      $this->invokeProtectedMethod('buildQueueMessage', [$id, 10, 5, TRUE])
    );
    $this->assertSame(
      'Queue worker a & "b" <c> \'d\'',
      $this->invokeProtectedMethod('buildQueueMessage', [$id, 1, 5, FALSE])
    );
  }

}
