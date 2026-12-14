<?php

declare(strict_types=1);

namespace Drupal\Tests\smtp\Kernel;

use Drupal\Component\Utility\DeprecationHelper;
use Drupal\KernelTests\KernelTestBase;
use Drupal\smtp\ConnectionTester\ConnectionTester;
use Drupal\smtp\Form\SMTPConfigForm;
use Drupal\smtp\Plugin\Mail\SMTPMailSystem;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Psr\Log\LoggerInterface;

/**
 * Tests that code written against 8.x-1.4 keeps working.
 *
 * @group smtp
 * @group legacy
 */
#[Group('smtp')]
#[IgnoreDeprecations]
#[RunTestsInSeparateProcesses]
final class SmtpBackwardsCompatibilityTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['smtp', 'system'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['system', 'smtp']);
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    unset($GLOBALS['config']['smtp.settings']);
    parent::tearDown();
  }

  /**
   * Expects a deprecation message on every supported PHPUnit version.
   *
   * @param string $message
   *   The expected deprecation message.
   */
  private function expectSmtpDeprecation(string $message): void {
    // PHPUnit 11 and later have expectUserDeprecationMessage(). Drupal 10 runs
    // PHPUnit 9, where the Symfony PHPUnit bridge provides expectDeprecation()
    // instead.
    DeprecationHelper::backwardsCompatibleCall(\Drupal::VERSION, '11.4.0', fn() => $this->expectUserDeprecationMessage($message), fn() => $this->expectDeprecation($message));
  }

  /**
   * Tests a mail plugin subclass that still passes the logger factory.
   */
  public function testMailSystemAcceptsLoggerFactory(): void {
    $this->expectSmtpDeprecation('Passing the logger channel factory to Drupal\smtp\Plugin\Mail\SMTPMailSystem::__construct() is deprecated in smtp:8.x-1.5 and is removed from smtp:2.0.0. Pass the smtp.logger service instead. See https://www.drupal.org/node/3644943');

    $mail_system = new class (
      [],
      'SMTPMailSystem',
      [],
      $this->container->get('logger.factory'),
      $this->container->get('messenger'),
      $this->container->get('email.validator'),
      $this->container->get('config.factory'),
      $this->container->get('current_user'),
      $this->container->get('file_system'),
      $this->container->get('file.mime_type.guesser'),
      $this->container->get('renderer'),
      $this->container->get('session'),
    ) extends SMTPMailSystem {

      /**
       * Returns the logger the plugin ended up with.
       */
      public function getLogger(): LoggerInterface {
        return $this->logger;
      }

    };

    self::assertSame($this->container->get('smtp.logger'), $mail_system->getLogger());
  }

  /**
   * Tests the connection tester built with the three arguments of 8.x-1.4.
   */
  public function testConnectionTesterWithoutModuleHandler(): void {
    $this->expectSmtpDeprecation('Calling Drupal\smtp\ConnectionTester\ConnectionTester::__construct() without the $module_handler argument is deprecated in smtp:8.x-1.5 and it is required in smtp:2.0.0. See https://www.drupal.org/node/3644943');

    $tester = new ConnectionTester(
      $this->container->get('config.factory'),
      $this->container->get('smtp.logger'),
      $this->container->get('plugin.manager.mail'),
    );

    // SMTP is off by default, so no connection is attempted. Getting this far
    // means the module handler was available to look for Mail System.
    self::assertFalse($tester->testConnection());
    $requirements = $tester->hookRequirements('runtime');
    self::assertSame('SMTP module is enabled but turned off.', $requirements['smtp_connection']['value']);
  }

  /**
   * Tests that subclasses of the settings form can call isOverridden().
   */
  public function testConfigFormIsOverridden(): void {
    $this->expectSmtpDeprecation('Drupal\smtp\Form\SMTPConfigForm::isOverridden() is deprecated in smtp:8.x-1.5 and is removed from smtp:2.0.0. Use \Drupal\Core\Config\Config::hasOverrides() on the smtp.settings config instead. See https://www.drupal.org/node/3644943');

    $GLOBALS['config']['smtp.settings']['smtp_host'] = 'override.example.com';
    $this->container->get('config.factory')->clearStaticCache();

    $form = new class ($this->container->get('config.factory'), $this->container->get('config.typed')) extends SMTPConfigForm {

      /**
       * Exposes isOverridden().
       */
      public function publicIsOverridden(string $name): bool {
        // Calling the deprecated method is the point of this test.
        // @phpstan-ignore-next-line
        return $this->isOverridden($name);
      }

    };

    self::assertTrue($form->publicIsOverridden('smtp_host'));
    self::assertFalse($form->publicIsOverridden('smtp_port'));
  }

}
