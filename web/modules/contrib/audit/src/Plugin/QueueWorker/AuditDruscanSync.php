<?php

declare(strict_types=1);

namespace Drupal\audit\Plugin\QueueWorker;

use Drupal\audit\Service\AuditCronScheduler;
use Drupal\audit\Service\AuditScoreStorage;
use Drupal\audit\Service\DruscanClientInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Queue\Attribute\QueueWorker;
use Drupal\Core\Queue\QueueWorkerBase;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Sends audit data to the DruScan API.
 *
 * This worker is intentionally separate from the recalculation worker so
 * network I/O cannot block analyzer processing or share its time budget.
 * Runtime guards mirror the cron scheduler so a state change between
 * enqueue and execution (DruScan disabled, no data calculated, rate
 * limited) results in a silent no-op rather than a wasted request.
 */
#[QueueWorker(
  id: 'audit_druscan_sync',
  title: new TranslatableMarkup('DruScan API Sync'),
  cron: ['time' => 30],
)]
final class AuditDruscanSync extends QueueWorkerBase implements ContainerFactoryPluginInterface {

  /**
   * Constructs an AuditDruscanSync queue worker.
   *
   * @param array<string, mixed> $configuration
   *   Plugin configuration array.
   * @param string $plugin_id
   *   The plugin ID.
   * @param mixed $plugin_definition
   *   The plugin definition.
   * @param \Drupal\audit\Service\DruscanClientInterface $druscanClient
   *   The DruScan client service.
   * @param \Drupal\audit\Service\AuditScoreStorage $scoreStorage
   *   The audit score storage service.
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory service.
   * @param \Drupal\audit\Service\AuditCronScheduler $scheduler
   *   The audit cron scheduler service.
   * @param \Psr\Log\LoggerInterface $logger
   *   The logger service.
   */
  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    protected DruscanClientInterface $druscanClient,
    protected AuditScoreStorage $scoreStorage,
    protected ConfigFactoryInterface $configFactory,
    protected AuditCronScheduler $scheduler,
    protected LoggerInterface $logger,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * {@inheritdoc}
   *
   * @param \Symfony\Component\DependencyInjection\ContainerInterface $container
   *   The service container.
   * @param array<string, mixed> $configuration
   *   Plugin configuration array.
   * @param string $plugin_id
   *   The plugin ID.
   * @param mixed $plugin_definition
   *   The plugin definition.
   */
  public static function create(
    ContainerInterface $container,
    array $configuration,
    $plugin_id,
    $plugin_definition,
  ): static {
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('audit.druscan_client'),
      $container->get('audit.score_storage'),
      $container->get('config.factory'),
      $container->get('audit.cron_scheduler'),
      $container->get('logger.factory')->get('audit'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function processItem($data): void {
    // DruScan was disabled between enqueue and execution: drop this item and
    // clear out anything else still queued for either worker.
    if (!(bool) $this->configFactory->get('audit.settings')->get('druscan.enabled')) {
      $this->scheduler->purgeQueues();
      return;
    }

    if (!$this->druscanClient->isConfigured()) {
      return;
    }

    if ($this->scoreStorage->getLastCalculatedAt() === 0) {
      return;
    }

    if (!$this->druscanClient->isSyncAllowed()) {
      return;
    }

    if (!$this->druscanClient->hasNewDataToSync()) {
      return;
    }

    try {
      $result = $this->druscanClient->sendAuditData();
      if (!$result['success']) {
        $this->logger->warning('DruScan sync via cron: @message', [
          '@message' => $result['message'],
        ]);
      }
    }
    catch (\Exception $e) {
      $this->logger->error('DruScan sync via cron failed: @message', [
        '@message' => $e->getMessage(),
      ]);
    }
  }

}
