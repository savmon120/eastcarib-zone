<?php

declare(strict_types=1);

namespace Drupal\smtp\Hook;

use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslationInterface;
use Drupal\smtp\ConnectionTester\ConnectionTester;
use PHPMailer\PHPMailer\PHPMailer;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Requirements hook implementations for the SMTP module.
 */
final class SmtpRequirementsHooks {

  use StringTranslationTrait;

  /**
   * The lowest PHPMailer version the module works with.
   */
  private const PHPMAILER_MINIMUM_VERSION = '7.4.0';

  /**
   * Requirement severity levels, as core has always numbered them.
   *
   * These match both the REQUIREMENT_* constants, which Drupal 12 removed,
   * and the backing values of the RequirementSeverity enum, which Drupal 11.2
   * added.
   */
  private const SEVERITY_INFO = -1;
  private const SEVERITY_ERROR = 2;

  public function __construct(
    #[Autowire(service: 'smtp.connection_tester')]
    private readonly ConnectionTester $connectionTester,
    private readonly ModuleHandlerInterface $moduleHandler,
    TranslationInterface $string_translation,
  ) {
    $this->setStringTranslation($string_translation);
  }

  /**
   * Implements hook_runtime_requirements().
   *
   * Drupal 11.1 and earlier reach this through smtp_requirements().
   */
  #[Hook('runtime_requirements')]
  public function runtime(): array {
    $requirements = [];

    if (!class_exists(PHPMailer::class)) {
      $requirements['smtp_phpmailer'] = [
        'title' => (string) $this->t('SMTP: PHPMailer Library'),
        'value' => (string) $this->t('Missing'),
        'severity' => $this->severity(self::SEVERITY_ERROR),
        'description' => $this->t('PHPMailer is Required for SMTP to function.'),
      ];
      // If PHPMailer is not found, SMTP should not be set as the mail system.
      $this->disableSmtp();
      return $requirements;
    }

    $installed_version = PHPMailer::VERSION;
    $reflector = new \ReflectionClass(PHPMailer::class);
    $requirements['smtp_phpmailer'] = [
      'title' => (string) $this->t('SMTP: PHPMailer library'),
      'value' => $installed_version,
      'description' => $this->t('PHPMailer is located at %path', ['%path' => $reflector->getFileName()]),
    ];

    if (!version_compare($installed_version, self::PHPMAILER_MINIMUM_VERSION, '>=')) {
      $requirements['smtp_phpmailer']['severity'] = $this->severity(self::SEVERITY_ERROR);
      $requirements['smtp_phpmailer']['description'] = (string) $this->t("PHPMailer library @version or higher is required. Please install a newer version by executing 'composer update' in your site's root directory.", [
        '@version' => self::PHPMAILER_MINIMUM_VERSION,
      ]);
      // If incorrect version, SMTP should not be set as the mail system.
      $this->disableSmtp();
      return $requirements;
    }

    $requirements['smtp_phpmailer']['severity'] = $this->severity(self::SEVERITY_INFO);
    $this->connectionTester->testConnection();
    foreach ($this->connectionTester->hookRequirements('runtime') as $key => $requirement) {
      // The connection tester reports integer severities, which are part of
      // its API.
      $requirement['severity'] = $this->severity($requirement['severity']);
      $requirements[$key] = $requirement;
    }
    return $requirements;
  }

  /**
   * Converts a severity level to what the running core expects.
   *
   * @param int $level
   *   The severity level: -1 (info), 0 (OK), 1 (warning) or 2 (error).
   *
   * @return \Drupal\Core\Extension\Requirement\RequirementSeverity|int
   *   The enum case from Drupal 11.2, the integer level before that.
   */
  private function severity(int $level): RequirementSeverity|int {
    // The enum was added in Drupal 11.2 and is the only thing Drupal 12
    // accepts; Drupal 10 only knows the integer levels.
    return enum_exists(RequirementSeverity::class) ? RequirementSeverity::from($level) : $level;
  }

  /**
   * Restores the previous mail system.
   */
  private function disableSmtp(): void {
    $this->moduleHandler->loadInclude('smtp', 'install');
    _disable_smtp();
  }

}
