<?php

namespace Drupal\mailsystem_test\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Mail\MailManagerInterface;
use Drupal\Core\Render\RendererInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * A mailsystem test controller for use by tests in this file.
 */
class MailsystemTestController extends ControllerBase {

  public function __construct(
    protected RendererInterface $renderer,
    protected MailManagerInterface $mailManager,
  ) {}

  /**
   * Composes and optionally sends an email message.
   *
   * @return \Symfony\Component\HttpFoundation\Response
   *   The redirect response object.
   */
  public function sendMail() {

    // Explicitly render something to initialize the theme registry to make
    // sure that an initialized theme registry is properly switched.
    $render = ['#theme' => 'item_list'];
    $this->renderer->render($render);

    $module = 'mailsystem_test';
    $key = 'theme_test';
    $to = 'theme_test@example.com';
    $langcode = $this->languageManager()->getDefaultLanguage()->getId();
    $this->mailManager->mail($module, $key, $to, $langcode);
    return new Response('', 204);
  }

}
