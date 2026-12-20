<?php

namespace Drupal\mailsystem_test\Plugin\Mail;

use Drupal\Core\Mail\Attribute\Mail;
use Drupal\Core\Mail\MailInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Provides a 'Dummy' plugin to format emails.
 */
#[Mail(
  id: 'mailsystem_dummyformatter',
  label: new TranslatableMarkup('Dummy Mailsystem formatter Plugin'),
  description: new TranslatableMarkup('Dummy Plugin to debug the email on formatting ,does not sending anything.'),
)]
class DummyFormatter implements MailInterface {

  /**
   * {@inheritdoc}
   */
  public function format(array $message) {
    // TODO: Implement format() method.
    \dump([
      'Subject' => $message['subject'],
      'Body' => $message['body'],
      'Headers' => $message['headers'],
    ], 'DummyFormatter: format()');
    return $message;
  }

  /**
   * {@inheritdoc}
   */
  public function mail(array $message) {
    return FALSE;
  }

}
