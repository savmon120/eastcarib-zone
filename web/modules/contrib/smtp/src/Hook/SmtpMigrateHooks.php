<?php

declare(strict_types=1);

namespace Drupal\smtp\Hook;

use Drupal\Core\Hook\Attribute\Hook;

/**
 * Migrate hook implementations for the SMTP module.
 */
final class SmtpMigrateHooks {

  /**
   * Implements hook_migration_plugins_alter().
   *
   * Adds mapping for SmtpMailSystem in d7_system_mail.
   */
  #[Hook('migration_plugins_alter')]
  public function migrationPluginsAlter(array &$migrations): void {
    if (isset($migrations['d7_system_mail'])) {
      $migrations['d7_system_mail']['process']['interface/default']['map']['SmtpMailSystem'] = 'SMTPMailSystem';
    }
  }

}
