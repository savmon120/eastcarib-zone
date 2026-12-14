<?php

declare(strict_types=1);

namespace Drupal\Tests\smtp\Kernel;

use Drupal\Component\Serialization\Yaml;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Kernel tests for smtp_update_8009() and smtp_update_8010().
 *
 * @group smtp
 */
#[Group('smtp')]
#[RunTestsInSeparateProcesses]
final class SmtpUpdate8009Test extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['smtp', 'system'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    // Only smtp.settings exists on a site that installed 8.x-1.4 or earlier.
    $this->installConfig(['smtp']);
    $this->config('smtp.advanced')->delete();

    if (!function_exists('smtp_update_8009')) {
      require_once dirname(__DIR__, 3) . '/smtp.install';
    }
  }

  /**
   * Tests that the update creates smtp.advanced, switched off.
   */
  public function testUpdateCreatesDisabledAdvancedSettings(): void {
    self::assertTrue($this->config('smtp.advanced')->isNew());

    smtp_update_8009();
    $this->container->get('config.factory')->clearStaticCache();

    $advanced = $this->config('smtp.advanced');
    self::assertFalse($advanced->isNew());
    self::assertFalse($advanced->get('enabled'));

    // An updated site ends up with exactly what a fresh install gets.
    $install = Yaml::decode(file_get_contents(dirname(__DIR__, 3) . '/config/install/smtp.advanced.yml'));
    $data = $advanced->getRawData();
    unset($data['_core']);
    self::assertSame($install, $data);
    self::assertTrue($data['ssl__verify_peer']);
    self::assertTrue($data['ssl__verify_peer_name']);
  }

  /**
   * Tests that enabling the advanced settings after the update is harmless.
   */
  public function testUpdatedSiteKeepsPhpDefaults(): void {
    smtp_update_8009();
    $this->config('smtp.advanced')->set('enabled', TRUE)->save();

    /** @var \Drupal\smtp\Plugin\Mail\SMTPMailSystem $mail_system */
    $mail_system = $this->container->get('plugin.manager.mail')->createInstance('SMTPMailSystem');
    $get_options = new \ReflectionMethod($mail_system, 'getAdvancedOptions');

    // Only PHP's own defaults are passed on: certificates are still verified.
    self::assertEquals([
      'ssl' => [
        'verify_peer' => TRUE,
        'verify_peer_name' => TRUE,
        'allow_self_signed' => FALSE,
        'SNI_enabled' => TRUE,
      ],
    ], $get_options->invoke($mail_system));
  }

  /**
   * Tests that update 8010 repairs what development snapshots stored.
   */
  public function testUpdate8010RestoresVerification(): void {
    $this->config('smtp.advanced')
      ->setData([
        'enabled' => TRUE,
        'socket__bindto' => '',
        'ssl__peer_name' => '',
        'ssl__verify_peer' => FALSE,
        'ssl__verify_peer_name' => FALSE,
        'ssl__allow_self_signed' => TRUE,
        'ssl__cafile' => '/etc/ssl/ca.pem',
        'ssl__capath' => '',
        'ssl__local_cert' => '',
        'ssl__local_pk' => '',
        'ssl__passphrase' => '',
        'ssl__verify_depth' => '',
        'ssl__SNI_enabled' => FALSE,
      ])
      ->save();

    smtp_update_8010();
    $this->container->get('config.factory')->clearStaticCache();

    $advanced = $this->config('smtp.advanced');
    self::assertTrue($advanced->get('ssl__verify_peer'));
    self::assertTrue($advanced->get('ssl__verify_peer_name'));
    self::assertTrue($advanced->get('ssl__SNI_enabled'));
    // Everything else is left alone.
    self::assertTrue($advanced->get('enabled'));
    self::assertTrue($advanced->get('ssl__allow_self_signed'));
    self::assertSame('/etc/ssl/ca.pem', $advanced->get('ssl__cafile'));
  }

  /**
   * Tests that update 8010 does not create the configuration.
   */
  public function testUpdate8010WithoutConfig(): void {
    smtp_update_8010();
    $this->container->get('config.factory')->clearStaticCache();

    self::assertTrue($this->config('smtp.advanced')->isNew());
  }

}
