<?php

declare(strict_types=1);

namespace Drupal\Tests\audit\Unit\Service;

use Drupal\audit\Service\AuditCronScheduler;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\Queue\QueueFactory;
use Drupal\Core\Queue\QueueInterface;
use Drupal\Core\State\StateInterface;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;

/**
 * @coversDefaultClass \Drupal\audit\Service\AuditCronScheduler
 * @group audit
 */
#[Group('audit')]
#[AllowMockObjectsWithoutExpectations]
class AuditCronSchedulerTest extends UnitTestCase {

  private const NOW = 2_000_000_000;

  /**
   * The config factory mock.
   *
   * @var \Drupal\Core\Config\ConfigFactoryInterface&\PHPUnit\Framework\MockObject\MockObject
   */
  private ConfigFactoryInterface&MockObject $configFactory;

  /**
   * The state service mock.
   *
   * @var \Drupal\Core\State\StateInterface&\PHPUnit\Framework\MockObject\MockObject
   */
  private StateInterface&MockObject $state;

  /**
   * The queue factory mock.
   *
   * @var \Drupal\Core\Queue\QueueFactory&\PHPUnit\Framework\MockObject\MockObject
   */
  private QueueFactory&MockObject $queueFactory;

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
   * The recalculate queue mock.
   *
   * @var \Drupal\Core\Queue\QueueInterface&\PHPUnit\Framework\MockObject\MockObject
   */
  private QueueInterface&MockObject $recalcQueue;

  /**
   * The sync queue mock.
   *
   * @var \Drupal\Core\Queue\QueueInterface&\PHPUnit\Framework\MockObject\MockObject
   */
  private QueueInterface&MockObject $syncQueue;

  /**
   * The scheduler service under test.
   *
   * @var \Drupal\audit\Service\AuditCronScheduler
   */
  private AuditCronScheduler $scheduler;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->configFactory = $this->createMock(ConfigFactoryInterface::class);
    $this->state = $this->createMock(StateInterface::class);
    $this->queueFactory = $this->createMock(QueueFactory::class);
    $this->time = $this->createMock(TimeInterface::class);
    $this->logger = $this->createMock(LoggerInterface::class);

    $this->recalcQueue = $this->createMock(QueueInterface::class);
    $this->syncQueue = $this->createMock(QueueInterface::class);

    $this->queueFactory->method('get')
      ->willReturnCallback(fn(string $name) => match ($name) {
        AuditCronScheduler::QUEUE_RECALCULATE => $this->recalcQueue,
        AuditCronScheduler::QUEUE_SYNC => $this->syncQueue,
        default => NULL,
      });

    $this->time->method('getRequestTime')->willReturn(self::NOW);

    $this->scheduler = new AuditCronScheduler(
      $this->configFactory,
      $this->state,
      $this->queueFactory,
      $this->time,
      $this->logger,
    );
  }

  /**
   * @covers ::run
   * @covers ::purgeQueues
   */
  public function testRunPurgesQueuesWhenDruscanDisabled(): void {
    $this->mockDruscanEnabled(FALSE);

    $this->recalcQueue->method('numberOfItems')->willReturn(3);
    $this->syncQueue->method('numberOfItems')->willReturn(1);

    $this->recalcQueue->expects($this->once())->method('deleteQueue');
    $this->syncQueue->expects($this->once())->method('deleteQueue');

    $this->recalcQueue->expects($this->never())->method('createItem');
    $this->syncQueue->expects($this->never())->method('createItem');

    $this->scheduler->run();
  }

  /**
   * @covers ::run
   * @covers ::scheduleRecalculation
   */
  public function testRecalculationEnqueuedWhenIntervalElapsed(): void {
    $this->mockDruscanEnabled(TRUE);
    $this->mockTimestamps(
      lastCalculated: self::NOW - AuditCronScheduler::RECALCULATE_INTERVAL - 1,
      lastSynced: self::NOW,
    );

    $this->recalcQueue->method('numberOfItems')->willReturn(0);
    $this->syncQueue->method('numberOfItems')->willReturn(0);

    $this->recalcQueue->expects($this->once())->method('createItem');
    $this->syncQueue->expects($this->never())->method('createItem');

    $this->scheduler->run();
  }

  /**
   * @covers ::scheduleRecalculation
   */
  public function testRecalculationSkippedWhenIntervalNotElapsed(): void {
    $this->mockDruscanEnabled(TRUE);
    // The data was already synced at the same point it was calculated, so
    // neither a recalculation (interval not elapsed) nor a sync (no fresh
    // data) should be enqueued on this run.
    $this->mockTimestamps(
      lastCalculated: self::NOW - 100,
      lastSynced: self::NOW - 100,
    );

    $this->recalcQueue->method('numberOfItems')->willReturn(0);
    $this->syncQueue->method('numberOfItems')->willReturn(0);

    $this->recalcQueue->expects($this->never())->method('createItem');
    $this->syncQueue->expects($this->never())->method('createItem');

    $this->scheduler->run();
  }

  /**
   * @covers ::scheduleRecalculation
   */
  public function testRecalculationSkippedWhenAlreadyQueued(): void {
    $this->mockDruscanEnabled(TRUE);
    $this->mockTimestamps(lastCalculated: 0, lastSynced: 0);

    $this->recalcQueue->method('numberOfItems')->willReturn(1);
    $this->syncQueue->method('numberOfItems')->willReturn(0);

    $this->recalcQueue->expects($this->never())->method('createItem');

    $this->scheduler->run();
  }

  /**
   * @covers ::scheduleSync
   */
  public function testSyncEnqueuedWhenFreshDataAndIntervalElapsed(): void {
    $this->mockDruscanEnabled(TRUE);
    $this->mockTimestamps(
      lastCalculated: self::NOW - 100,
      lastSynced: self::NOW - AuditCronScheduler::SYNC_INTERVAL - 1,
    );

    $this->recalcQueue->method('numberOfItems')->willReturn(0);
    $this->syncQueue->method('numberOfItems')->willReturn(0);

    $this->syncQueue->expects($this->once())->method('createItem');

    $this->scheduler->run();
  }

  /**
   * @covers ::scheduleSync
   */
  public function testSyncSkippedWhenNoFreshData(): void {
    $this->mockDruscanEnabled(TRUE);
    $this->mockTimestamps(
      lastCalculated: self::NOW - 5000,
      lastSynced: self::NOW - 4000,
    );

    $this->recalcQueue->method('numberOfItems')->willReturn(0);
    $this->syncQueue->method('numberOfItems')->willReturn(0);

    $this->syncQueue->expects($this->never())->method('createItem');

    $this->scheduler->run();
  }

  /**
   * @covers ::scheduleSync
   */
  public function testSyncSkippedWhenSyncedWithinInterval(): void {
    $this->mockDruscanEnabled(TRUE);
    $this->mockTimestamps(
      lastCalculated: self::NOW - 100,
      lastSynced: self::NOW - 1000,
    );

    $this->recalcQueue->method('numberOfItems')->willReturn(0);
    $this->syncQueue->method('numberOfItems')->willReturn(0);

    $this->syncQueue->expects($this->never())->method('createItem');

    $this->scheduler->run();
  }

  /**
   * @covers ::scheduleSync
   */
  public function testSyncEnqueuedWhenFirstEverSyncReady(): void {
    $this->mockDruscanEnabled(TRUE);
    $this->mockTimestamps(lastCalculated: self::NOW - 100, lastSynced: 0);

    $this->recalcQueue->method('numberOfItems')->willReturn(0);
    $this->syncQueue->method('numberOfItems')->willReturn(0);

    $this->syncQueue->expects($this->once())->method('createItem');

    $this->scheduler->run();
  }

  /**
   * Mocks the DruScan enabled configuration setting.
   */
  private function mockDruscanEnabled(bool $enabled): void {
    $config = $this->createMock(ImmutableConfig::class);
    $config->method('get')->with('druscan.enabled')->willReturn($enabled);
    $this->configFactory->method('get')->with('audit.settings')->willReturn($config);
  }

  /**
   * Mocks the State API timestamp values for last-calculated and last-synced.
   */
  private function mockTimestamps(int $lastCalculated, int $lastSynced): void {
    $this->state->method('get')->willReturnCallback(
      fn(string $key, mixed $default = NULL) => match ($key) {
        AuditCronScheduler::STATE_LAST_CALCULATED_AT => $lastCalculated,
        AuditCronScheduler::STATE_LAST_SYNCED_AT => $lastSynced,
        default => $default,
      },
    );
  }

}
