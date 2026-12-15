<?php

declare(strict_types=1);

namespace Drupal\audit\Plugin\QueueWorker;

use Drupal\audit\AuditAnalyzerPluginManager;
use Drupal\audit\Service\AuditRunner;
use Drupal\audit\Service\AuditScoreStorage;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Queue\Attribute\QueueWorker;
use Drupal\Core\Queue\QueueWorkerBase;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Runs all analyzers, recalculates the project score, and stamps state.
 *
 * The cron scheduler enqueues at most one item in this queue per 24h window;
 * the worker itself enforces a 12h freshness guard so a manual recalculation
 * via the admin UI right before cron runs is honored as authoritative data.
 *
 * When DruScan is disabled the worker exits without doing any work — the
 * scheduler will also have purged the queue, this is a defense-in-depth.
 */
#[QueueWorker(
  id: 'audit_recalculate',
  title: new TranslatableMarkup('Audit Recalculate'),
  cron: ['time' => 90],
)]
final class AuditRecalculate extends QueueWorkerBase implements ContainerFactoryPluginInterface {

  /**
   * Worker-side guard: skip recalculation if data is fresher than this.
   */
  private const FRESHNESS_GUARD = 43200;

  /**
   * Constructs an AuditRecalculate instance.
   *
   * @param array<string, mixed> $configuration
   *   A configuration array containing information about the plugin instance.
   * @param string $plugin_id
   *   The plugin ID for the plugin instance.
   * @param mixed $plugin_definition
   *   The plugin implementation definition.
   * @param \Drupal\audit\AuditAnalyzerPluginManager $pluginManager
   *   The audit analyzer plugin manager.
   * @param \Drupal\audit\Service\AuditRunner $runner
   *   The audit runner service.
   * @param \Drupal\audit\Service\AuditScoreStorage $scoreStorage
   *   The audit score storage service.
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory.
   * @param \Drupal\Component\Datetime\TimeInterface $time
   *   The time service.
   * @param \Psr\Log\LoggerInterface $logger
   *   The logger.
   */
  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    protected AuditAnalyzerPluginManager $pluginManager,
    protected AuditRunner $runner,
    protected AuditScoreStorage $scoreStorage,
    protected ConfigFactoryInterface $configFactory,
    protected TimeInterface $time,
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
   *   A configuration array containing information about the plugin instance.
   * @param string $plugin_id
   *   The plugin ID for the plugin instance.
   * @param mixed $plugin_definition
   *   The plugin implementation definition.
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
      $container->get('plugin.manager.audit_analyzer'),
      $container->get('audit.runner'),
      $container->get('audit.score_storage'),
      $container->get('config.factory'),
      $container->get('datetime.time'),
      $container->get('logger.factory')->get('audit'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function processItem($data): void {
    if (!(bool) $this->configFactory->get('audit.settings')->get('druscan.enabled')) {
      return;
    }

    $now = $this->time->getRequestTime();
    $lastCalculated = $this->scoreStorage->getLastCalculatedAt();
    if ($lastCalculated > 0 && ($now - $lastCalculated) < self::FRESHNESS_GUARD) {
      $this->logger->debug('Audit recalculation skipped: data is fresh (calculated @ago seconds ago).', [
        '@ago' => $now - $lastCalculated,
      ]);
      return;
    }

    foreach (array_keys($this->pluginManager->getDefinitions()) as $analyzerId) {
      $this->runner->runAnalyzer((string) $analyzerId);
    }

    $this->scoreStorage->calculateAndSaveProjectScore();
  }

  /**
   * Exposes the freshness guard threshold for downstream callers/tests.
   */
  public static function getFreshnessGuard(): int {
    return self::FRESHNESS_GUARD;
  }

}
