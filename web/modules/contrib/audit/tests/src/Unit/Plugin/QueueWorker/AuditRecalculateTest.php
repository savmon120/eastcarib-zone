<?php

declare(strict_types=1);

namespace Drupal\Tests\audit\Unit\Plugin\QueueWorker;

use Drupal\audit\AuditAnalyzerPluginManager;
use Drupal\audit\Plugin\QueueWorker\AuditRecalculate;
use Drupal\audit\Service\AuditRunner;
use Drupal\audit\Service\AuditScoreStorage;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;

/**
 * @coversDefaultClass \Drupal\audit\Plugin\QueueWorker\AuditRecalculate
 * @group audit
 */
#[Group('audit')]
#[AllowMockObjectsWithoutExpectations]
class AuditRecalculateTest extends UnitTestCase {

  private const NOW = 2_000_000_000;

  /**
   * The audit analyzer plugin manager mock.
   *
   * @var \Drupal\audit\AuditAnalyzerPluginManager&\PHPUnit\Framework\MockObject\MockObject
   */
  private AuditAnalyzerPluginManager&MockObject $pluginManager;

  /**
   * The audit runner mock.
   *
   * @var \Drupal\audit\Service\AuditRunner&\PHPUnit\Framework\MockObject\MockObject
   */
  private AuditRunner&MockObject $runner;

  /**
   * The audit score storage mock.
   *
   * @var \Drupal\audit\Service\AuditScoreStorage&\PHPUnit\Framework\MockObject\MockObject
   */
  private AuditScoreStorage&MockObject $scoreStorage;

  /**
   * The config factory mock.
   *
   * @var \Drupal\Core\Config\ConfigFactoryInterface&\PHPUnit\Framework\MockObject\MockObject
   */
  private ConfigFactoryInterface&MockObject $configFactory;

  /**
   * The time service mock.
   *
   * @var \Drupal\Component\Datetime\TimeInterface&\PHPUnit\Framework\MockObject\MockObject
   */
  private TimeInterface&MockObject $time;

  /**
   * The logger mock.
   *
   * @var \Psr\Log\LoggerInterface&\PHPUnit\Framework\MockObject\MockObject
   */
  private LoggerInterface&MockObject $logger;

  /**
   * The audit recalculate queue worker under test.
   *
   * @var \Drupal\audit\Plugin\QueueWorker\AuditRecalculate
   */
  private AuditRecalculate $worker;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->pluginManager = $this->createMock(AuditAnalyzerPluginManager::class);
    $this->runner = $this->createMock(AuditRunner::class);
    $this->scoreStorage = $this->createMock(AuditScoreStorage::class);
    $this->configFactory = $this->createMock(ConfigFactoryInterface::class);
    $this->time = $this->createMock(TimeInterface::class);
    $this->logger = $this->createMock(LoggerInterface::class);

    $this->time->method('getRequestTime')->willReturn(self::NOW);

    $this->worker = new AuditRecalculate(
      [],
      'audit_recalculate',
      ['title' => 'Audit Recalculate'],
      $this->pluginManager,
      $this->runner,
      $this->scoreStorage,
      $this->configFactory,
      $this->time,
      $this->logger,
    );
  }

  /**
   * @covers ::processItem
   */
  public function testProcessItemSkipsWhenDruscanDisabled(): void {
    $this->mockDruscanEnabled(FALSE);

    $this->runner->expects($this->never())->method('runAnalyzer');
    $this->scoreStorage->expects($this->never())->method('calculateAndSaveProjectScore');

    $this->worker->processItem(['scheduled_at' => self::NOW]);
  }

  /**
   * @covers ::processItem
   */
  public function testProcessItemSkipsWhenDataIsFresh(): void {
    $this->mockDruscanEnabled(TRUE);
    $this->scoreStorage->method('getLastCalculatedAt')
      ->willReturn(self::NOW - 100);

    $this->runner->expects($this->never())->method('runAnalyzer');
    $this->scoreStorage->expects($this->never())->method('calculateAndSaveProjectScore');

    $this->worker->processItem(['scheduled_at' => self::NOW]);
  }

  /**
   * @covers ::processItem
   */
  public function testProcessItemRunsAllAnalyzersAndRecalculatesScore(): void {
    $this->mockDruscanEnabled(TRUE);
    $this->scoreStorage->method('getLastCalculatedAt')
      ->willReturn(self::NOW - AuditRecalculate::getFreshnessGuard() - 1);

    $this->pluginManager->method('getDefinitions')->willReturn([
      'status' => ['id' => 'status'],
      'security' => ['id' => 'security'],
    ]);

    $called = [];
    $this->runner->expects($this->exactly(2))
      ->method('runAnalyzer')
      ->willReturnCallback(function (string $id) use (&$called): array {
        $called[] = $id;
        return ['audit_id' => $id, 'status' => 'completed'];
      });

    $this->scoreStorage->expects($this->once())
      ->method('calculateAndSaveProjectScore');

    $this->worker->processItem(['scheduled_at' => self::NOW]);

    $this->assertSame(['status', 'security'], $called);
  }

  /**
   * @covers ::processItem
   */
  public function testProcessItemRunsWhenNoPreviousCalculation(): void {
    $this->mockDruscanEnabled(TRUE);
    $this->scoreStorage->method('getLastCalculatedAt')->willReturn(0);

    $this->pluginManager->method('getDefinitions')->willReturn([
      'status' => ['id' => 'status'],
    ]);

    $this->runner->expects($this->once())
      ->method('runAnalyzer')
      ->with('status');

    $this->scoreStorage->expects($this->once())
      ->method('calculateAndSaveProjectScore');

    $this->worker->processItem(['scheduled_at' => self::NOW]);
  }

  /**
   * Mocks the DruScan enabled configuration setting.
   */
  private function mockDruscanEnabled(bool $enabled): void {
    $config = $this->createMock(ImmutableConfig::class);
    $config->method('get')->with('druscan.enabled')->willReturn($enabled);
    $this->configFactory->method('get')->with('audit.settings')->willReturn($config);
  }

}
