<?php

declare(strict_types=1);

namespace Drupal\Tests\smtp\Kernel;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Logger\RfcLogLevel;
use Drupal\Core\Logger\RfcLoggerTrait;
use Drupal\KernelTests\KernelTestBase;
use Drupal\smtp\ConnectionTester\ConnectionTester;
use Drupal\smtp\Logger\SmtpLogger;
use Drupal\smtp\Plugin\Mail\SMTPMailSystem;
use PHPMailer\PHPMailer\PHPMailer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Psr\Log\LoggerInterface;

/**
 * Tests that the module's services are wired together in a real container.
 *
 * @group smtp
 */
#[Group('smtp')]
#[RunTestsInSeparateProcesses]
final class SmtpServicesTest extends KernelTestBase implements LoggerInterface {

  use RfcLoggerTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['smtp', 'system'];

  /**
   * The log records received, as [level, message] pairs.
   *
   * @var array
   */
  protected array $logRecords = [];

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    $container->register('smtp_test.logger', self::class)
      ->setSynthetic(TRUE)
      ->addTag('logger');
    $container->set('smtp_test.logger', $this);
  }

  /**
   * {@inheritdoc}
   */
  public function log($level, $message, array $context = []): void {
    if (($context['channel'] ?? '') === 'smtp') {
      $this->logRecords[] = [$level, (string) $message];
    }
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['system', 'smtp']);
  }

  /**
   * Tests that the mail plugin, logger and connection tester can be built.
   */
  public function testServicesAreInstantiable(): void {
    self::assertInstanceOf(SmtpLogger::class, $this->container->get('smtp.logger'));
    self::assertInstanceOf(ConnectionTester::class, $this->container->get('smtp.connection_tester'));

    $mail_system = $this->container->get('plugin.manager.mail')->createInstance('SMTPMailSystem');
    self::assertInstanceOf(SMTPMailSystem::class, $mail_system);

    // The plugin logs through the level-aware logger.
    $logger = new \ReflectionProperty($mail_system, 'logger');
    self::assertSame($this->container->get('smtp.logger'), $logger->getValue($mail_system));
  }

  /**
   * Tests that a fresh install only logs errors and worse.
   */
  public function testDefaultLogLevelDropsInformationalMessages(): void {
    self::assertSame(RfcLogLevel::ERROR, $this->config('smtp.settings')->get('log_level'));

    $logger = $this->container->get('smtp.logger');
    $logger->info('Sending mail to: somebody');
    $logger->warning('A warning');
    $logger->error('An error');
    $logger->critical('A critical error');

    self::assertSame([
      [RfcLogLevel::ERROR, 'An error'],
      [RfcLogLevel::CRITICAL, 'A critical error'],
    ], $this->logRecords);
  }

  /**
   * Tests that the configured log level reaches the logger.
   */
  public function testConfiguredLogLevelIsUsed(): void {
    $this->config('smtp.settings')->set('log_level', RfcLogLevel::INFO)->save();

    $logger = $this->container->get('smtp.logger');
    $logger->debug('A debug message');
    $logger->info('Sending mail to: somebody');

    self::assertSame([[RfcLogLevel::INFO, 'Sending mail to: somebody']], $this->logRecords);
  }

  /**
   * Tests that a settings.php override of log_level reaches the logger.
   */
  public function testOverriddenLogLevelIsUsed(): void {
    $GLOBALS['config']['smtp.settings']['log_level'] = RfcLogLevel::DEBUG;
    $this->container->get('config.factory')->clearStaticCache();

    $this->container->get('smtp.logger')->debug('A debug message');

    self::assertSame([[RfcLogLevel::DEBUG, 'A debug message']], $this->logRecords);
  }

  /**
   * Tests that a site without log_level (before update 8008) logs errors.
   */
  public function testMissingLogLevelFallsBackToError(): void {
    $this->config('smtp.settings')->clear('log_level')->save();

    $logger = $this->container->get('smtp.logger');
    $logger->notice('A notice');
    $logger->error('An error');

    self::assertSame([[RfcLogLevel::ERROR, 'An error']], $this->logRecords);
  }

  /**
   * Tests that the connection test uses the advanced settings.
   *
   * @param bool $enabled
   *   Whether the advanced settings are enabled.
   * @param array $expected
   *   The stream context options expected on the mailer.
   *
   * @dataProvider providerConnectionTesterAdvancedOptions
   */
  #[DataProvider('providerConnectionTesterAdvancedOptions')]
  public function testConnectionTesterAdvancedOptions(bool $enabled, array $expected): void {
    $this->config('smtp.settings')->set('smtp_on', TRUE)->set('smtp_host', 'smtp.example.com')->save();
    $this->config('smtp.advanced')
      ->set('enabled', $enabled)
      ->set('ssl__verify_peer_name', FALSE)
      ->set('ssl__cafile', '/etc/ssl/ca.pem')
      ->set('ssl__local_cert', '/etc/ssl/client.pem')
      ->save();

    $mailer = new class (TRUE) extends PHPMailer {

      /**
       * The options in place when the connection was attempted.
       *
       * @var array|null
       */
      public ?array $optionsAtConnect = NULL;

      /**
       * {@inheritdoc}
       */
      public function smtpConnect($options = NULL) {
        $this->optionsAtConnect = $this->SMTPOptions;
        return TRUE;
      }

    };
    /** @var \Drupal\smtp\ConnectionTester\ConnectionTester $tester */
    $tester = $this->container->get('smtp.connection_tester');
    $tester->setMailer($mailer);

    self::assertTrue($tester->testConnection());
    self::assertEquals($expected, $mailer->optionsAtConnect);
  }

  /**
   * Provides cases for testConnectionTesterAdvancedOptions().
   */
  public static function providerConnectionTesterAdvancedOptions(): array {
    return [
      'disabled' => [FALSE, []],
      'enabled' => [
        TRUE,
        [
          'ssl' => [
            'verify_peer' => TRUE,
            'verify_peer_name' => FALSE,
            'allow_self_signed' => FALSE,
            'cafile' => '/etc/ssl/ca.pem',
            'local_cert' => '/etc/ssl/client.pem',
            'SNI_enabled' => TRUE,
          ],
        ],
      ],
    ];
  }

  /**
   * Tests the runtime requirements while SMTP is switched off.
   *
   * This runs the real hook, so it also proves that the connection tester
   * service gets every constructor argument it needs.
   */
  public function testRuntimeRequirementsWhenOff(): void {
    $this->container->get('module_handler')->loadInclude('smtp', 'install');

    $requirements = smtp_requirements('runtime');

    self::assertArrayHasKey('smtp_phpmailer', $requirements);
    self::assertArrayHasKey('smtp_connection', $requirements);
    self::assertSame('SMTP module is enabled but turned off.', $requirements['smtp_connection']['value']);
    self::assertSame([], array_filter($this->logRecords, static fn (array $record) => $record[0] <= RfcLogLevel::ERROR));
  }

}
