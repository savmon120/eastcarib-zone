<?php

namespace Drupal\mailsystem_test\Plugin\Mail;

use Drupal\Core\Mail\Attribute\Mail;
use Drupal\Core\Mail\MailInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Provides a 'Dummy' plugin to format emails.
 */
#[Mail(
  id: 'mailsystem_dummysender',
  label: new TranslatableMarkup('Dummy Mailsystem sender Plugin'),
  description: new TranslatableMarkup('Dummy Plugin to debug the email instead of sending and does nothing on formatting.'),
)]
class DummySender implements MailInterface {

  /**
   * {@inheritdoc}
   */
  public function format(array $message) {
    return $message;
  }

  /**
   * {@inheritdoc}
   */
  public function mail(array $message) {
    // TODO: Implement format() method.
    \dump([
      'Subject' => $message['subject'],
      'Body' => $message['body'],
      'Headers' => $message['headers'],
    ], 'DummySender: mail()');
    return $message;
  }

}
