<?php

declare(strict_types=1);

namespace Drupal\audit\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Queue\QueueFactory;
use Drupal\Core\State\StateInterface;
use Psr\Log\LoggerInterface;

/**
 * Schedules recalculation and DruScan sync work from cron.
 *
 * Keeps hook_cron() lightweight: this service decides whether to enqueue
 * a recalculation or a sync item, and guarantees at most one pending item
 * per queue. When DruScan integration is disabled both queues are purged
 * so stale items from a previously-enabled state cannot run.
 *
 * Timing rules:
 * - Recalculation is enqueued once every 24h.
 * - Sync is enqueued once every 24h AND only if there is fresh data
 *   (state.last_calculated_at > state.last_synced_at).
 */
class AuditCronScheduler {

  /**
   * Queue name for the recalculation worker.
   */
  public const QUEUE_RECALCULATE = 'audit_recalculate';

  /**
   * Queue name for the DruScan sync worker.
   */
  public const QUEUE_SYNC = 'audit_druscan_sync';

  /**
   * State key for the last successful recalculation timestamp.
   */
  public const STATE_LAST_CALCULATED_AT = 'audit.last_calculated_at';

  /**
   * State key for the last successful DruScan sync timestamp.
   *
   * Kept in sync with DruscanClient::STATE_LAST_SYNCED_AT.
   */
  public const STATE_LAST_SYNCED_AT = 'audit.druscan_last_synced_at';

  /**
   * Minimum interval between automatic recalculations, in seconds.
   */
  public const RECALCULATE_INTERVAL = 86400;

  /**
   * Minimum interval between automatic sync attempts, in seconds.
   */
  public const SYNC_INTERVAL = 86400;

  public function __construct(
    protected readonly ConfigFactoryInterface $configFactory,
    protected readonly StateInterface $state,
    protected readonly QueueFactory $queueFactory,
    protected readonly TimeInterface $time,
    protected readonly LoggerInterface $logger,
  ) {}

  /**
   * Entry point called from hook_cron().
   */
  public function run(): void {
    if (!$this->isDruscanEnabled()) {
      $this->purgeQueues();
      return;
    }

    $now = $this->time->getRequestTime();
    $this->scheduleRecalculation($now);
    $this->scheduleSync($now);
  }

  /**
   * Enqueues a recalculation item when due and not already queued.
   */
  protected function scheduleRecalculation(int $now): void {
    $queue = $this->queueFactory->get(self::QUEUE_RECALCULATE);
    if ($queue->numberOfItems() > 0) {
      return;
    }

    $lastCalculated = (int) $this->state->get(self::STATE_LAST_CALCULATED_AT, 0);
    if ($lastCalculated > 0 && ($now - $lastCalculated) < self::RECALCULATE_INTERVAL) {
      return;
    }

    $queue->createItem(['scheduled_at' => $now]);
  }

  /**
   * Enqueues a sync item when there is fresh data and the interval has passed.
   */
  protected function scheduleSync(int $now): void {
    $queue = $this->queueFactory->get(self::QUEUE_SYNC);
    if ($queue->numberOfItems() > 0) {
      return;
    }

    $lastCalculated = (int) $this->state->get(self::STATE_LAST_CALCULATED_AT, 0);
    $lastSynced = (int) $this->state->get(self::STATE_LAST_SYNCED_AT, 0);

    // No fresh data — last recalculation already covered by a previous sync.
    if ($lastCalculated <= $lastSynced) {
      return;
    }

    // Throttle to one sync per 24h regardless of recalculation frequency.
    if ($lastSynced > 0 && ($now - $lastSynced) < self::SYNC_INTERVAL) {
      return;
    }

    $queue->createItem(['scheduled_at' => $now]);
  }

  /**
   * Empties both queues. Used when DruScan is disabled.
   */
  public function purgeQueues(): void {
    $recalculate = $this->queueFactory->get(self::QUEUE_RECALCULATE);
    if ($recalculate->numberOfItems() > 0) {
      $recalculate->deleteQueue();
    }

    $sync = $this->queueFactory->get(self::QUEUE_SYNC);
    if ($sync->numberOfItems() > 0) {
      $sync->deleteQueue();
    }
  }

  /**
   * Checks whether the DruScan integration is enabled.
   */
  public function isDruscanEnabled(): bool {
    return (bool) $this->configFactory->get('audit.settings')->get('druscan.enabled');
  }

}
