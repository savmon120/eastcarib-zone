<?php

declare(strict_types=1);

namespace Drupal\audit\Hook;

use Drupal\audit\Service\AuditCronScheduler;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\StringTranslation\StringTranslationTrait;

/**
 * Hook implementations of the Audit module: cron, help and local tasks.
 */
class AuditHooks {

  use StringTranslationTrait;

  /**
   * Constructs an AuditHooks object.
   *
   * @param \Drupal\audit\Service\AuditCronScheduler $cronScheduler
   *   The cron scheduler.
   */
  public function __construct(
    protected AuditCronScheduler $cronScheduler,
  ) {}

  /**
   * Implements hook_cron().
   *
   * Delegates to the AuditCronScheduler service. The scheduler is intentionally
   * lightweight: it decides whether a recalculation or a sync needs to be
   * enqueued and guarantees at most one pending item per queue. Heavy work
   * (running analyzers, calling the DruScan API) happens later in the dedicated
   * queue workers, where each has its own time budget.
   */
  #[Hook('cron')]
  public function cron(): void {
    $this->cronScheduler->run();
  }

  /**
   * Implements hook_help().
   */
  #[Hook('help')]
  public function help(string $route_name): ?string {
    if ($route_name === 'help.page.audit') {
      return '<p>' . $this->t('The Audit module provides tools for auditing and analyzing Drupal sites. Enable submodules to activate specific analyzers.') . '</p>';
    }
    return NULL;
  }

  /**
   * Implements hook_menu_local_tasks_alter().
   *
   * Hides the detail page local task from the primary tabs. The task only
   * exists so that detail pages share the same base_route as
   * Overview/Settings, making the primary tabs render on those pages.
   */
  #[Hook('menu_local_tasks_alter')]
  public function menuLocalTasksAlter(array &$data, ?string $route_name): void {
    if (isset($data['tabs'][0]['audit.reports.detail'])) {
      unset($data['tabs'][0]['audit.reports.detail']);
    }
  }

}
