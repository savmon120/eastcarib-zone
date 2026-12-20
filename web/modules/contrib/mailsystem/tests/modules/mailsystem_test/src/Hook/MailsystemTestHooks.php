<?php

namespace Drupal\mailsystem_test\Hook;

use Drupal\Component\Utility\DeprecationHelper;
use Drupal\Core\Render\RendererInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\user\Entity\User;
use Drupal\Core\Hook\Attribute\Hook;

/**
 * Hook implementations for mailsystem_test.
 */
class MailsystemTestHooks {

  use StringTranslationTrait;

  public function __construct(
    protected AccountInterface $currentUser,
    protected RendererInterface $renderer,
  ) {}

  /**
   * Implements hook_mail().
   */
  #[Hook('mail')]
  public function mail($key, &$message, $params) {
    switch ($key) {
      case 'theme_test':
        $account = User::load($this->currentUser->id());
        $username = [
          '#theme' => 'username',
          '#account' => $account,
        ];
        $message['subject'] = $this->t('Testing mail theme.');
        $message['body'][] = $this->renderer->renderInIsolation($username);
        break;
    }
  }

}
