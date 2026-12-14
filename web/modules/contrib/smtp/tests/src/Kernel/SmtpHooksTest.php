<?php

declare(strict_types=1);

namespace Drupal\Tests\smtp\Kernel;

use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\KernelTests\KernelTestBase;
use Drupal\smtp\Hook\SmtpExtensionHooks;
use Drupal\smtp\Hook\SmtpHelpHooks;
use Drupal\smtp\Hook\SmtpMailHooks;
use Drupal\smtp\Hook\SmtpMigrateHooks;
use Drupal\smtp\Hook\SmtpRequirementsHooks;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the hook classes and the procedural hooks that delegate to them.
 *
 * @group smtp
 */
#[Group('smtp')]
#[RunTestsInSeparateProcesses]
final class SmtpHooksTest extends KernelTestBase {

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
   * Tests that every hook class is a service the procedural hooks can get.
   *
   * @dataProvider providerHookClasses
   */
  #[DataProvider('providerHookClasses')]
  public function testHookServices(string $class): void {
    self::assertInstanceOf($class, $this->container->get($class));
  }

  /**
   * Provides the hook classes.
   */
  public static function providerHookClasses(): array {
    return [
      [SmtpExtensionHooks::class],
      [SmtpHelpHooks::class],
      [SmtpMailHooks::class],
      [SmtpMigrateHooks::class],
      [SmtpRequirementsHooks::class],
    ];
  }

  /**
   * Tests that hook_mail() fills in the test message only.
   */
  public function testMail(): void {
    $params = ['subject' => 'Test subject', 'body' => ['Test body']];

    $message = ['subject' => '', 'body' => []];
    $this->container->get('module_handler')->invoke('smtp', 'mail', ['smtp-test', &$message, $params]);
    self::assertSame('Test subject', $message['subject']);
    self::assertSame(['Test body'], $message['body']);

    $message = ['subject' => '', 'body' => []];
    $this->container->get('module_handler')->invoke('smtp', 'mail', ['other', &$message, $params]);
    self::assertSame('', $message['subject']);
    self::assertSame([], $message['body']);
  }

  /**
   * Tests that the Drupal 7 mail system name is mapped to the plugin ID.
   */
  public function testMigrationPluginsAlter(): void {
    $migrations = ['d7_system_mail' => [], 'other' => []];
    $this->container->get('module_handler')->alter('migration_plugins', $migrations);

    self::assertSame('SMTPMailSystem', $migrations['d7_system_mail']['process']['interface/default']['map']['SmtpMailSystem']);
    self::assertSame([], $migrations['other']);
  }

  /**
   * Tests that installing Mail System stops SMTP being the mail system.
   */
  public function testModulesInstalled(): void {
    $this->config('smtp.settings')
      ->set('smtp_on', TRUE)
      ->set('prev_mail_system', 'test_mail_collector')
      ->save();
    $this->config('system.mail')->set('interface.default', 'SMTPMailSystem')->save();
    $module_handler = $this->container->get('module_handler');

    // Nothing changes for other modules, or during a configuration sync.
    $module_handler->invokeAll('modules_installed', [['node'], FALSE]);
    $module_handler->invokeAll('modules_installed', [['mailsystem'], TRUE]);
    self::assertTrue($this->config('smtp.settings')->get('smtp_on'));
    self::assertSame('SMTPMailSystem', $this->config('system.mail')->get('interface.default'));

    $module_handler->invokeAll('modules_installed', [['mailsystem'], FALSE]);
    self::assertFalse($this->config('smtp.settings')->get('smtp_on'));
    self::assertSame('test_mail_collector', $this->config('system.mail')->get('interface.default'));
  }

  /**
   * Tests the severities of the runtime requirements.
   *
   * Drupal 12 only accepts the RequirementSeverity enum, which does not exist
   * before Drupal 11.2, and the connection tester reports integers.
   */
  public function testRuntimeRequirementSeverities(): void {
    $requirements = $this->container->get(SmtpRequirementsHooks::class)->runtime();

    self::assertSame(['smtp_phpmailer', 'smtp_connection'], array_keys($requirements));
    if (enum_exists(RequirementSeverity::class)) {
      self::assertSame(RequirementSeverity::Info, $requirements['smtp_phpmailer']['severity']);
      self::assertSame(RequirementSeverity::OK, $requirements['smtp_connection']['severity']);
    }
    else {
      self::assertSame(-1, $requirements['smtp_phpmailer']['severity']);
      self::assertSame(0, $requirements['smtp_connection']['severity']);
    }

    // The procedural hook, which Drupal 11.2 and earlier call, returns the
    // same rows and nothing outside the runtime phase.
    $this->container->get('module_handler')->loadInclude('smtp', 'install');
    self::assertEquals($requirements, smtp_requirements('runtime'));
    self::assertSame([], smtp_requirements('install'));
    self::assertSame([], smtp_requirements('update'));
  }

}
