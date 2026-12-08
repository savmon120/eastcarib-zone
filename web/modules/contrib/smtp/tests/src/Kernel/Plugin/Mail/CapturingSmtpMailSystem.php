<?php

declare(strict_types=1);

namespace Drupal\Tests\smtp\Kernel\Plugin\Mail;

use Drupal\smtp\Plugin\Mail\SMTPMailSystem;

/**
 * An SMTP mail system that captures the mailer instead of sending.
 */
final class CapturingSmtpMailSystem extends SMTPMailSystem {

  /**
   * The variables passed to smtpMailerSend().
   *
   * @var array
   */
  public array $sent = [];

  /**
   * {@inheritdoc}
   */
  public function smtpMailerSend(array $variables) {
    $this->sent = $variables;
    return TRUE;
  }

}
