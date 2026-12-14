<?php

declare(strict_types=1);

namespace Drupal\smtp_terminate_test\EventSubscriber;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Mail\MailManagerInterface;
use Drupal\smtp\Plugin\Mail\SMTPMailSystem;
use Drupal\smtp_terminate_test\TestMailer;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Event subscriber.
 */
final class SmtpTerminateSubscriber implements EventSubscriberInterface {

  /**
   * The mail manager.
   */
  protected MailManagerInterface $mailManager;

  /**
   * The entity type manager.
   */
  protected EntityTypeManagerInterface $entityTypeManager;

  /**
   * Constructs a new SmtpTerminateSubscriber.
   *
   * @param \Drupal\Core\Mail\MailManagerInterface $mailManager
   *   The mail manager.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   */
  public function __construct(MailManagerInterface $mailManager, EntityTypeManagerInterface $entityTypeManager) {
    $this->mailManager = $mailManager;
    $this->entityTypeManager = $entityTypeManager;
  }

  /**
   * Sends an email when the kernel terminates.
   */
  public function onTerminate(): void {
    $system = $this->mailManager->createInstance('SMTPMailSystem');
    assert($system instanceof SMTPMailSystem);
    try {
      $system->smtpMailerSend([
        'mailer' => new TestMailer(),
        'from' => 'admin@example.com',
        'to' => 'user@example.com',
        'mail_system' => $system,
      ]);
    }
    catch (\Throwable $e) {
      $message = $e->getMessage();
      if (strlen($message) > 64) {
        $message = substr($message, 0, 63) . '…';
      }
      $this->entityTypeManager->getStorage('entity_test')
        ->create(['name' => $message])
        ->save();
    }
  }

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [KernelEvents::TERMINATE => ['onTerminate', 300]];
  }

}
