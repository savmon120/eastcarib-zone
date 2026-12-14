<?php

declare(strict_types=1);

namespace Drupal\Tests\smtp\Unit\Plugin\Mail;

use Drupal\Component\Utility\EmailValidator;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Core\Logger\RfcLogLevel;
use Drupal\Core\Messenger\MessengerInterface;
use Drupal\Core\Render\RendererInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\smtp\Plugin\Mail\SMTPMailSystem;
use Drupal\Tests\UnitTestCase;
use PHPMailer\PHPMailer\Exception as PHPMailerException;
use PHPMailer\PHPMailer\PHPMailer;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Mime\MimeTypeGuesserInterface;

/**
 * Tests the parts of SMTPMailSystem that changed after 8.x-1.4.
 *
 * Covers the advanced (stream context) options, the log_level driven
 * debugging, the inlined smtpMailerSend() and the subject, To and Reply-To
 * handling.
 *
 * @group smtp
 * @coversDefaultClass \Drupal\smtp\Plugin\Mail\SMTPMailSystem
 */
#[Group('smtp')]
#[AllowMockObjectsWithoutExpectations]
final class SMTPMailSystemSendTest extends UnitTestCase {

  /**
   * The logger mock handed to the mail system.
   *
   * @var \Drupal\Core\Logger\LoggerChannelInterface&\PHPUnit\Framework\MockObject\MockObject
   */
  protected $logger;

  /**
   * The session handed to the mail system.
   *
   * @var \Symfony\Component\HttpFoundation\Session\Session
   */
  protected $session;

  /**
   * The renderer mock handed to the mail system.
   *
   * @var \Drupal\Core\Render\RendererInterface&\PHPUnit\Framework\MockObject\MockObject
   */
  protected $renderer;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $container = new ContainerBuilder();
    $container->set('string_translation', $this->getStringTranslationStub());
    \Drupal::setContainer($container);

    $this->logger = $this->createMock(LoggerChannelInterface::class);
    $this->renderer = $this->createMock(RendererInterface::class);
    $this->session = new Session(new MockArraySessionStorage());
  }

  /**
   * Builds a config object that answers get() with and without a key.
   *
   * @param array $values
   *   The config values.
   *
   * @return \Drupal\Core\Config\ImmutableConfig
   *   The config object.
   */
  protected function createConfig(array $values): ImmutableConfig {
    $config = $this->createMock(ImmutableConfig::class);
    $config->method('get')->willReturnCallback(
      static fn ($key = '') => $key === '' ? $values : ($values[$key] ?? NULL)
    );
    return $config;
  }

  /**
   * Builds the mail system under test.
   *
   * @param array $settings
   *   Values for smtp.settings, merged over working defaults.
   * @param array|null $advanced
   *   Values for smtp.advanced.
   * @param \PHPMailer\PHPMailer\PHPMailer|null $php_mailer
   *   The PHPMailer instance to use. Defaults to one that never connects.
   * @param bool $capture
   *   TRUE to make smtpMailerSend() return its argument instead of sending.
   *
   * @return \Drupal\smtp\Plugin\Mail\SMTPMailSystem
   *   The mail system.
   */
  protected function createMailSystem(array $settings = [], ?array $advanced = NULL, ?PHPMailer $php_mailer = NULL, bool $capture = TRUE): SMTPMailSystem {
    $settings += [
      'smtp_host' => 'smtp.example.com',
      'smtp_hostbackup' => '',
      'smtp_port' => 25,
      'smtp_protocol' => 'standard',
      'smtp_autotls' => FALSE,
      'smtp_timeout' => 30,
      'smtp_username' => '',
      'smtp_password' => '',
      'smtp_reroute_address' => '',
      'smtp_keepalive' => FALSE,
      'smtp_debug_level' => 2,
      'log_level' => RfcLogLevel::ERROR,
    ];
    $advanced ??= ['enabled' => FALSE];

    $configs = [
      'smtp.settings' => $this->createConfig($settings),
      'smtp.advanced' => $this->createConfig($advanced),
      'system.site' => $this->createConfig(['name' => 'Mock site', 'mail' => 'site@example.com']),
    ];
    $config_factory = $this->createMock(ConfigFactoryInterface::class);
    $config_factory->method('get')->willReturnCallback(static fn ($name) => $configs[$name]);

    $php_mailer ??= new SmtpTestMailer();

    return new class (
      [],
      'SMTPMailSystem',
      [],
      $this->logger,
      $this->createMock(MessengerInterface::class),
      new EmailValidator(),
      $config_factory,
      $this->createMock(AccountProxyInterface::class),
      $this->createMock(FileSystemInterface::class),
      $this->createMock(MimeTypeGuesserInterface::class),
      $this->renderer,
      $this->session,
      $php_mailer,
      $capture,
    ) extends SMTPMailSystem {

      /**
       * The PHPMailer instance returned by getMailer().
       *
       * @var \PHPMailer\PHPMailer\PHPMailer
       */
      public PHPMailer $phpMailer;

      /**
       * Whether smtpMailerSend() returns its argument instead of sending.
       *
       * @var bool
       */
      public bool $capture;

      public function __construct(...$arguments) {
        $this->capture = array_pop($arguments);
        $this->phpMailer = array_pop($arguments);
        parent::__construct(...$arguments);
      }

      /**
       * {@inheritdoc}
       */
      protected function getMailer() {
        return $this->phpMailer;
      }

      /**
       * Returns the debug output buffered for the current message.
       */
      public function getDebugLogs(): array {
        return $this->debugLogs;
      }

      /**
       * Sets the debug output buffered for the current message.
       */
      public function setDebugLogs(array $debug_logs): void {
        $this->debugLogs = $debug_logs;
      }

      /**
       * {@inheritdoc}
       */
      public function smtpMailerSend(array $variables) {
        return $this->capture ? $variables : parent::smtpMailerSend($variables);
      }

    };
  }

  /**
   * Returns a message shaped like the one MailManager::doMail() builds.
   *
   * @param array $overrides
   *   Top level message keys to override.
   * @param array $headers
   *   Headers to add or override.
   *
   * @return array
   *   The message.
   */
  protected function getMessage(array $overrides = [], array $headers = []): array {
    return $overrides + [
      'id' => 'smtp_test',
      'module' => 'smtp',
      'key' => 'test',
      'to' => 'to@example.com',
      'from' => 'from@example.com',
      'reply-to' => NULL,
      'langcode' => 'en',
      'params' => [],
      'send' => TRUE,
      'subject' => 'A subject',
      'body' => 'A body',
      'headers' => $headers + [
        'MIME-Version' => '1.0',
        'Content-Type' => 'text/plain; charset=UTF-8; format=flowed; delsp=yes',
        'Content-Transfer-Encoding' => '8Bit',
        'X-Mailer' => 'Drupal',
        'From' => 'from@example.com',
        'Sender' => 'from@example.com',
        'Return-Path' => 'from@example.com',
      ],
    ];
  }

  /**
   * Tests that enabled advanced settings become PHPMailer stream options.
   *
   * @covers \Drupal\smtp\Plugin\Mail\SMTPMailSystem::mail
   * @covers \Drupal\smtp\Plugin\Mail\SMTPMailSystem::getAdvancedOptions
   */
  public function testAdvancedOptionsAreApplied(): void {
    $mail_system = $this->createMailSystem([], [
      'enabled' => TRUE,
      'socket__bindto' => '192.0.2.10:0',
      'ssl__peer_name' => 'mail.example.com',
      'ssl__verify_peer' => TRUE,
      'ssl__verify_peer_name' => TRUE,
      'ssl__allow_self_signed' => TRUE,
      'ssl__cafile' => '/etc/ssl/ca.pem',
      'ssl__capath' => '',
      'ssl__local_cert' => '/etc/ssl/client.pem',
      'ssl__local_pk' => '/etc/ssl/client.key',
      'ssl__passphrase' => 'secret',
      'ssl__verify_depth' => '3',
      'ssl__SNI_enabled' => TRUE,
    ]);

    $result = $mail_system->mail($this->getMessage());

    self::assertSame([
      'socket' => ['bindto' => '192.0.2.10:0'],
      'ssl' => [
        'peer_name' => 'mail.example.com',
        'verify_peer' => TRUE,
        'verify_peer_name' => TRUE,
        'allow_self_signed' => TRUE,
        'cafile' => '/etc/ssl/ca.pem',
        'local_cert' => '/etc/ssl/client.pem',
        'local_pk' => '/etc/ssl/client.key',
        'passphrase' => 'secret',
        'verify_depth' => '3',
        'SNI_enabled' => TRUE,
      ],
    ], $result['mailer']->SMTPOptions);
  }

  /**
   * Tests that unchecked options are passed on as FALSE.
   *
   * PHP verifies peers and uses SNI by default, so leaving FALSE out would
   * make it impossible to switch either of them off.
   *
   * @covers \Drupal\smtp\Plugin\Mail\SMTPMailSystem::getAdvancedOptions
   */
  public function testAdvancedOptionsPassFalse(): void {
    $mail_system = $this->createMailSystem([], [
      'enabled' => TRUE,
      'socket__bindto' => '',
      'ssl__peer_name' => '',
      'ssl__verify_peer' => FALSE,
      'ssl__verify_peer_name' => FALSE,
      'ssl__allow_self_signed' => FALSE,
      'ssl__cafile' => '',
      'ssl__verify_depth' => '',
      'ssl__SNI_enabled' => FALSE,
    ]);

    $result = $mail_system->mail($this->getMessage());

    self::assertSame([
      'ssl' => [
        'verify_peer' => FALSE,
        'verify_peer_name' => FALSE,
        'allow_self_signed' => FALSE,
        'SNI_enabled' => FALSE,
      ],
    ], $result['mailer']->SMTPOptions);
  }

  /**
   * Tests that neither "enabled" nor non-option keys leak into the options.
   *
   * @covers \Drupal\smtp\Plugin\Mail\SMTPMailSystem::getAdvancedOptions
   */
  public function testAdvancedOptionsSkipNonOptionKeys(): void {
    $mail_system = $this->createMailSystem([], [
      'enabled' => TRUE,
      'langcode' => 'en',
      '_core' => ['default_config_hash' => 'abc'],
      'ssl__' => 'ignored',
      'ssl__cafile' => '/etc/ssl/ca.pem',
    ]);

    $result = $mail_system->mail($this->getMessage());

    self::assertSame(['ssl' => ['cafile' => '/etc/ssl/ca.pem']], $result['mailer']->SMTPOptions);
  }

  /**
   * Tests that stored advanced settings are ignored until they are enabled.
   *
   * @covers \Drupal\smtp\Plugin\Mail\SMTPMailSystem::mail
   */
  public function testAdvancedOptionsIgnoredWhenDisabled(): void {
    $mail_system = $this->createMailSystem([], [
      'enabled' => FALSE,
      'ssl__allow_self_signed' => TRUE,
      'ssl__cafile' => '/etc/ssl/ca.pem',
    ]);

    $result = $mail_system->mail($this->getMessage());

    self::assertSame([], $result['mailer']->SMTPOptions);
  }

  /**
   * Tests that a missing smtp.advanced config object does not break sending.
   *
   * This is the state of a site that deployed the code but has not run
   * smtp_update_8009() yet.
   *
   * @covers \Drupal\smtp\Plugin\Mail\SMTPMailSystem::mail
   */
  public function testAdvancedOptionsWithEmptyConfig(): void {
    $mail_system = $this->createMailSystem([], []);

    $result = $mail_system->mail($this->getMessage());

    self::assertSame([], $result['mailer']->SMTPOptions);
  }

  /**
   * Tests that the subject survives the header encoding done in mail().
   *
   * @param string $subject
   *   The subject passed to mail().
   *
   * @covers \Drupal\smtp\Plugin\Mail\SMTPMailSystem::mail
   * @dataProvider providerSubject
   */
  #[DataProvider('providerSubject')]
  public function testSubjectEncoding(string $subject): void {
    $mail_system = $this->createMailSystem();

    $result = $mail_system->mail($this->getMessage(['subject' => $subject]));
    $mailer = $result['mailer'];
    self::assertTrue($mailer->preSend());

    self::assertSame(1, preg_match('/^Subject: (.*?)\r\n(?=\S)/ms', $mailer->getSentMIMEMessage(), $matches));
    $unfolded = preg_replace('/\r\n\s+/', ' ', $matches[1]);
    self::assertSame($subject, iconv_mime_decode($unfolded, 0, 'UTF-8'));
  }

  /**
   * Provides subjects for testSubjectEncoding().
   */
  public static function providerSubject(): array {
    return [
      'ascii' => ['Password reset for example.com'],
      'utf-8' => ['Réinitialisation du mot de passe à Zürich'],
      'multibyte' => ['パスワードの再設定 [example.com]'],
      'long utf-8' => [trim(str_repeat('Benachrichtigung über Änderungen ', 8))],
    ];
  }

  /**
   * Tests that a NULL recipient does not trigger an explode() deprecation.
   *
   * @covers \Drupal\smtp\Plugin\Mail\SMTPMailSystem::mail
   */
  public function testNullRecipient(): void {
    $mail_system = $this->createMailSystem();

    $result = $mail_system->mail($this->getMessage(['to' => NULL], ['Cc' => 'cc@example.com']));

    self::assertSame([], $result['mailer']->getToAddresses());
    self::assertSame([['cc@example.com', '']], $result['mailer']->getCcAddresses());
  }

  /**
   * Tests that a Reply-To header without an address is skipped.
   *
   * PHPMailer throws "Invalid address: (Reply-To)" when it is handed an empty
   * address.
   *
   * @param string $reply_to
   *   The Reply-To header value.
   * @param array $expected
   *   The reply-to addresses expected on the mailer.
   *
   * @covers \Drupal\smtp\Plugin\Mail\SMTPMailSystem::mail
   * @dataProvider providerReplyTo
   */
  #[DataProvider('providerReplyTo')]
  public function testReplyTo(string $reply_to, array $expected): void {
    $mail_system = $this->createMailSystem();

    $result = $mail_system->mail($this->getMessage([], ['Reply-To' => $reply_to]));

    self::assertSame($expected, array_values($result['mailer']->getReplyToAddresses()));
  }

  /**
   * Provides Reply-To headers for testReplyTo().
   */
  public static function providerReplyTo(): array {
    return [
      'empty' => ['', []],
      'name only' => ['Somebody <>', []],
      'same as from' => ['from@example.com', []],
      'different' => ['reply@example.com', [['reply@example.com', '']]],
      'different with name' => ['Somebody <reply@example.com>', [['reply@example.com', 'Somebody']]],
    ];
  }

  /**
   * Tests that SMTP debugging follows log_level, not the current user.
   *
   * @param mixed $log_level
   *   The configured log_level.
   * @param int $expected_debug
   *   The expected PHPMailer::$SMTPDebug.
   *
   * @covers \Drupal\smtp\Plugin\Mail\SMTPMailSystem::mail
   * @dataProvider providerDebugLogLevel
   */
  #[DataProvider('providerDebugLogLevel')]
  public function testDebuggingFollowsLogLevel($log_level, int $expected_debug): void {
    $mail_system = $this->createMailSystem(['log_level' => $log_level, 'smtp_debug_level' => 3]);

    $result = $mail_system->mail($this->getMessage());

    self::assertSame($expected_debug, $result['mailer']->SMTPDebug);
    self::assertSame($expected_debug > 0, $result['mailer']->Debugoutput instanceof \Closure);
  }

  /**
   * Provides log levels for testDebuggingFollowsLogLevel().
   */
  public static function providerDebugLogLevel(): array {
    return [
      'debug' => [RfcLogLevel::DEBUG, 3],
      'info' => [RfcLogLevel::INFO, 0],
      'error' => [RfcLogLevel::ERROR, 0],
      'not set (before update 8008)' => [NULL, 0],
    ];
  }

  /**
   * Tests that the debug output is sanitized, buffered and then logged.
   *
   * @covers \Drupal\smtp\Plugin\Mail\SMTPMailSystem::mail
   * @covers \Drupal\smtp\Plugin\Mail\SMTPMailSystem::debug
   */
  public function testDebugOutputIsSanitizedAndLogged(): void {
    $mail_system = $this->createMailSystem([
      'log_level' => RfcLogLevel::DEBUG,
      'smtp_username' => 'mailuser',
      'smtp_password' => 'Tr0ub4dor',
    ]);
    $result = $mail_system->mail($this->getMessage());

    // PHPMailer hands every debug line to the callable.
    ($result['mailer']->Debugoutput)('CLIENT -> SERVER: EHLO example.com', 1);
    ($result['mailer']->Debugoutput)('CLIENT -> SERVER: Tr0ub4dor', 1);

    self::assertSame([
      ['message' => 'CLIENT -> SERVER: EHLO example.com', 'level' => 1],
      ['message' => 'CLIENT -> SERVER: [REDACTED]', 'level' => 1],
    ], $mail_system->getDebugLogs());

    $this->renderer->expects(self::once())
      ->method('render')
      ->with([
        '#theme' => 'item_list',
        '#items' => [
          'CLIENT -> SERVER: EHLO example.com',
          'CLIENT -> SERVER: [REDACTED]',
        ],
      ])
      ->willReturn('rendered debug log');
    $this->logger->expects(self::once())
      ->method('log')
      ->with('debug', 'rendered debug log');

    $mail_system->debug();

    // The buffer is emptied, and the session was never needed: mail can be
    // sent after the response, when a session can no longer be started.
    self::assertSame([], $mail_system->getDebugLogs());
    self::assertFalse($this->session->isStarted());
  }

  /**
   * Tests that server replies mentioning a password stay readable.
   *
   * @param string $line
   *   A debug line that holds no secret.
   *
   * @covers \Drupal\smtp\Plugin\Mail\SMTPMailSystem::sanitizeDebugMessage
   * @testWith ["SMTP ERROR: Password command failed: 535 5.7.8 Error: authentication failed"]
   *           ["SERVER -> CLIENT: 535 Username and Password not accepted."]
   *           ["SERVER -> CLIENT: 250-PIPELINING bypass allowed"]
   */
  #[TestWith(['SMTP ERROR: Password command failed: 535 5.7.8 Error: authentication failed'])]
  #[TestWith(['SERVER -> CLIENT: 535 Username and Password not accepted.'])]
  #[TestWith(['SERVER -> CLIENT: 250-PIPELINING bypass allowed'])]
  public function testSanitizeKeepsServerReplies(string $line): void {
    $mail_system = $this->createMailSystem([
      'log_level' => RfcLogLevel::DEBUG,
      'smtp_username' => 'mailuser',
      'smtp_password' => 'Tr0ub4dor',
    ]);
    $result = $mail_system->mail($this->getMessage());

    ($result['mailer']->Debugoutput)($line, 1);

    self::assertSame([['message' => $line, 'level' => 1]], $mail_system->getDebugLogs());
  }

  /**
   * Tests that debug() logs nothing unless log_level is Debug.
   *
   * @covers \Drupal\smtp\Plugin\Mail\SMTPMailSystem::debug
   */
  public function testDebugIsSilentBelowDebugLevel(): void {
    $this->renderer->expects(self::never())->method('render');
    $this->logger->expects(self::never())->method('log');

    $mail_system = $this->createMailSystem(['log_level' => RfcLogLevel::INFO]);
    $mail_system->setDebugLogs([['message' => 'left over', 'level' => 1]]);
    $mail_system->debug();
  }

  /**
   * Tests a successful send through smtpMailerSend().
   *
   * @param bool $keepalive
   *   The smtp_keepalive setting.
   * @param int $expected_closes
   *   How often the SMTP connection is expected to be closed.
   *
   * @covers \Drupal\smtp\Plugin\Mail\SMTPMailSystem::mail
   * @covers \Drupal\smtp\Plugin\Mail\SMTPMailSystem::smtpMailerSend
   * @dataProvider providerKeepAlive
   */
  #[DataProvider('providerKeepAlive')]
  public function testSmtpMailerSendSuccess(bool $keepalive, int $expected_closes): void {
    $php_mailer = new SmtpTestMailer();
    $mail_system = $this->createMailSystem(['smtp_keepalive' => $keepalive], NULL, $php_mailer, FALSE);

    $this->logger->expects(self::once())
      ->method('info')
      ->with('Sending mail to: @to (subject: %subject)', ['@to' => 'to@example.com', '%subject' => 'A subject']);
    $this->logger->expects(self::never())->method('error');

    self::assertTrue($mail_system->mail($this->getMessage()));
    self::assertSame(1, $php_mailer->sendCalls);
    self::assertSame($expected_closes, $php_mailer->closeCalls);
    self::assertSame($keepalive, $php_mailer->SMTPKeepAlive);
  }

  /**
   * Tests that the log shows the subject as written, not header encoded.
   *
   * @covers \Drupal\smtp\Plugin\Mail\SMTPMailSystem::mail
   * @covers \Drupal\smtp\Plugin\Mail\SMTPMailSystem::smtpMailerSend
   */
  public function testLoggedSubjectIsReadable(): void {
    $php_mailer = new SmtpTestMailer();
    $mail_system = $this->createMailSystem([], NULL, $php_mailer, FALSE);

    $this->logger->expects(self::once())
      ->method('info')
      ->with('Sending mail to: @to (subject: %subject)', [
        '@to' => 'to@example.com',
        '%subject' => 'Réinitialisation à Zürich',
      ]);

    self::assertTrue($mail_system->mail($this->getMessage(['subject' => 'Réinitialisation à Zürich'])));
    self::assertSame('=?utf-8?Q?R=C3=A9initialisation_=C3=A0_Z=C3=BCrich?=', $php_mailer->Subject);
  }

  /**
   * Provides keep alive settings for testSmtpMailerSendSuccess().
   */
  public static function providerKeepAlive(): array {
    return [
      'keep alive off' => [FALSE, 1],
      'keep alive on' => [TRUE, 0],
    ];
  }

  /**
   * Tests that a failed send is logged and reported as FALSE.
   *
   * @covers \Drupal\smtp\Plugin\Mail\SMTPMailSystem::smtpMailerSend
   */
  public function testSmtpMailerSendFailure(): void {
    $php_mailer = new SmtpTestMailer();
    $php_mailer->sendException = new PHPMailerException('SMTP connect() failed.');
    $php_mailer->ErrorInfo = 'SMTP connect() failed.';
    $mail_system = $this->createMailSystem([], NULL, $php_mailer, FALSE);

    $this->logger->expects(self::once())
      ->method('error')
      ->with('Error sending e-mail from @from to @to: @error_message', [
        '@from' => 'from@example.com',
        '@to' => 'to@example.com',
        '@error_message' => 'SMTP connect() failed.',
      ]);

    self::assertFalse($mail_system->mail($this->getMessage()));
    self::assertSame(1, $php_mailer->sendCalls);
    self::assertSame(0, $php_mailer->closeCalls);
  }

  /**
   * Tests that the debug log is flushed whether or not the send succeeds.
   *
   * @param bool $fail
   *   Whether sending fails.
   *
   * @covers \Drupal\smtp\Plugin\Mail\SMTPMailSystem::smtpMailerSend
   * @testWith [false]
   *           [true]
   */
  #[TestWith([FALSE])]
  #[TestWith([TRUE])]
  public function testSmtpMailerSendFlushesDebugLog(bool $fail): void {
    $php_mailer = new SmtpTestMailer();
    $php_mailer->debugLine = 'SERVER -> CLIENT: 220 smtp.example.com ESMTP';
    if ($fail) {
      $php_mailer->sendException = new PHPMailerException('SMTP Error: data not accepted.');
    }
    $mail_system = $this->createMailSystem(['log_level' => RfcLogLevel::DEBUG], NULL, $php_mailer, FALSE);

    $this->renderer->method('render')->willReturn('rendered debug log');
    $this->logger->expects(self::once())
      ->method('log')
      ->with('debug', 'rendered debug log');

    self::assertSame(!$fail, $mail_system->mail($this->getMessage()));
    self::assertSame([], $mail_system->getDebugLogs());
    self::assertFalse($this->session->isStarted());
  }

  /**
   * Tests that the removed queue setting no longer short-circuits sending.
   *
   * Sites that still carry smtp_queue in their active configuration used to
   * get their mail put on a queue that nothing processed.
   *
   * @covers \Drupal\smtp\Plugin\Mail\SMTPMailSystem::mail
   */
  public function testLegacyQueueSettingIsIgnored(): void {
    $php_mailer = new SmtpTestMailer();
    $mail_system = $this->createMailSystem(['smtp_queue' => TRUE], NULL, $php_mailer, FALSE);

    self::assertTrue($mail_system->mail($this->getMessage()));
    self::assertSame(1, $php_mailer->sendCalls);
    self::assertFalse(function_exists('smtp_send_queue'));
  }

}

/**
 * A PHPMailer that records send() and smtpClose() instead of connecting.
 */
final class SmtpTestMailer extends PHPMailer {

  /**
   * The number of send() calls.
   *
   * @var int
   */
  public int $sendCalls = 0;

  /**
   * The number of smtpClose() calls.
   *
   * @var int
   */
  public int $closeCalls = 0;

  /**
   * An exception to throw from send().
   *
   * @var \Exception|null
   */
  public ?\Exception $sendException = NULL;

  /**
   * A line to emit through the debug output callable during send().
   *
   * @var string|null
   */
  public ?string $debugLine = NULL;

  /**
   * Constructs the mailer with exceptions on, as SMTPMailSystem does.
   */
  public function __construct() {
    parent::__construct(TRUE);
  }

  /**
   * {@inheritdoc}
   */
  public function send(): bool {
    $this->sendCalls++;
    if ($this->debugLine !== NULL && is_callable($this->Debugoutput)) {
      call_user_func($this->Debugoutput, $this->debugLine, $this->SMTPDebug);
    }
    if ($this->sendException) {
      throw $this->sendException;
    }
    return TRUE;
  }

  /**
   * {@inheritdoc}
   */
  public function smtpClose() {
    $this->closeCalls++;
  }

}
