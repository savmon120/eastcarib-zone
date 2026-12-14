<?php

declare(strict_types=1);

namespace Drupal\smtp\Hook;

use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Hook\Attribute\Hook;

/**
 * Hook implementations that react to other modules being installed.
 */
final class SmtpExtensionHooks {

  public function __construct(
    private readonly ModuleHandlerInterface $moduleHandler,
  ) {}

  /**
   * Implements hook_modules_installed().
   */
  #[Hook('modules_installed')]
  public function modulesInstalled(array $modules, bool $is_syncing = FALSE): void {
    // Mail System takes over choosing the mail plugin, so SMTP must stop
    // being the default mail system once it is installed.
    if (in_array('mailsystem', $modules) && !$is_syncing) {
      $this->moduleHandler->loadInclude('smtp', 'install');
      _disable_smtp();
    }
  }

}
