<?php

declare(strict_types=1);

namespace Drupal\smtp\Hook;

use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\Routing\RouteProviderInterface;
use Drupal\Core\Routing\UrlGeneratorInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslationInterface;

/**
 * Help hook implementations for the SMTP module.
 */
final class SmtpHelpHooks {

  use StringTranslationTrait;

  public function __construct(
    private readonly RouteProviderInterface $routeProvider,
    private readonly UrlGeneratorInterface $urlGenerator,
    TranslationInterface $string_translation,
  ) {
    $this->setStringTranslation($string_translation);
  }

  /**
   * Implements hook_help().
   */
  #[Hook('help')]
  public function help(string $route_name, RouteMatchInterface $route_match): ?string {
    switch ($route_name) {
      case 'help.page.smtp':
        $topic_link = $this->settingsOverrideTopicLink();
        $output = '';
        $output .= '<h2>' . $this->t('About') . '</h2>';
        $output .= '<p>' . $this->t('The SMTP Authentication Support module allows Drupal to send email directly to an SMTP server of your choice, instead of using the default PHP mail() function. This is useful for sites that need to use authenticated SMTP for outgoing mail, or that are hosted in environments where the PHP mail() function is unreliable or unavailable.') . '</p>';
        $output .= '<h2>' . $this->t('Uses') . '</h2>';
        $output .= '<dl>';
        $output .= '<dt>' . $this->t('Configuring SMTP settings') . '</dt>';
        $output .= '<dd>' . $this->t('Visit the <a href=":smtp-config">SMTP configuration page</a> to configure your SMTP server settings, including hostname, port, protocol, and authentication credentials.', [':smtp-config' => $this->urlGenerator->generateFromRoute('smtp.config')]) . '</dd>';
        $output .= '<dt>' . $this->t('Overriding configuration via settings.php') . '</dt>';
        $output .= '<dd>' . $this->t('You can override SMTP settings in your settings.php file for environment-specific configurations. This is especially useful for managing different settings across development, staging, and production environments, or for keeping sensitive credentials out of the database.') . $topic_link . '</dd>';
        $output .= '<dt>' . $this->t('Testing email delivery') . '</dt>';
        $output .= '<dd>' . $this->t('Use the email test feature on the configuration page to verify that your SMTP settings are working correctly before deploying to production.') . '</dd>';
        $output .= '</dl>';
        return $output;

      case 'smtp.config':
        return '<p>' . $this->t('All settings can be overridden in your settings.php file for environment-specific configurations.') . $this->settingsOverrideTopicLink() . '</p>';

      case 'smtp.advanced':
        return '<p>' . $this->t('For more information see <a href=":context-options">Context options and parameters</a>.', [':context-options' => 'https://www.php.net/manual/en/context.php']) . '</p>';
    }
    return NULL;
  }

  /**
   * Builds the link to the settings.php override help topic.
   *
   * Help topics are only available while the Help module is installed, so the
   * route may not exist.
   *
   * @return string
   *   A translated sentence linking to the help topic, with a leading space, or
   *   an empty string when help topics are not available.
   */
  private function settingsOverrideTopicLink(): string {
    if (!$this->routeProvider->getRoutesByNames(['help.help_topic'])) {
      return '';
    }
    return ' ' . $this->t('See <a href=":settings-override">Overriding SMTP configuration via settings.php</a> for details.', [
      ':settings-override' => $this->urlGenerator->generateFromRoute('help.help_topic', ['id' => 'smtp.settings_override']),
    ]);
  }

}
