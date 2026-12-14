<?php

declare(strict_types=1);

namespace Drupal\smtp\Hook;

use Drupal\Core\Hook\Attribute\Hook;

/**
 * Mail hook implementations for the SMTP module.
 */
final class SmtpMailHooks {

  /**
   * Implements hook_mail().
   */
  #[Hook('mail')]
  public function mail(string $key, array &$message, array $params): void {
    if ($key == 'smtp-test') {
      $message['subject'] = $params['subject'];
      $message['body'] = $params['body'];
    }
  }

}
