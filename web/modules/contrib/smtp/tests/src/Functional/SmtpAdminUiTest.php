<?php

declare(strict_types=1);

namespace Drupal\Tests\smtp\Functional;

use Drupal\Core\Logger\RfcLogLevel;
use Drupal\Tests\BrowserTestBase;

/**
 * Tests the administration pages added or reorganized after 8.x-1.4.
 *
 * @group smtp
 */
final class SmtpAdminUiTest extends BrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['smtp', 'help', 'block'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->drupalPlaceBlock('local_tasks_block');
    $this->drupalPlaceBlock('help_block');
  }

  /**
   * Reads configuration as the site under test last saved it.
   *
   * @param string $name
   *   The configuration name.
   *
   * @return \Drupal\Core\Config\Config
   *   The configuration object.
   */
  protected function readConfig(string $name) {
    // The test runner keeps its own static copy, which goes stale as soon as
    // the browser saves a form.
    $this->container->get('config.factory')->reset($name);
    return $this->config($name);
  }

  /**
   * Tests that the pages need the module's permission.
   */
  public function testAccess(): void {
    $paths = [
      'admin/config/system/smtp',
      'admin/config/system/smtp/advanced',
      'admin/config/system/smtp/test',
    ];

    $this->drupalLogin($this->drupalCreateUser(['access administration pages']));
    foreach ($paths as $path) {
      $this->drupalGet($path);
      $this->assertSession()->statusCodeEquals(403);
    }

    $this->drupalLogin($this->drupalCreateUser(['administer smtp module']));
    foreach ($paths as $path) {
      $this->drupalGet($path);
      $this->assertSession()->statusCodeEquals(200);
    }
  }

  /**
   * Tests the tabs, the contextual help and the help topics.
   */
  public function testTabsAndHelp(): void {
    // The Help module has its own permission from Drupal 10.2.
    $help_topics = version_compare(\Drupal::VERSION, '10.2.0', '>=');
    $help_permission = $help_topics ? 'access help pages' : 'access administration pages';
    $this->drupalLogin($this->drupalCreateUser(['administer smtp module', $help_permission]));

    $this->drupalGet('admin/config/system/smtp');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->linkExists('Settings');
    $this->assertSession()->linkExists('Advanced');
    $this->assertSession()->linkExists('Test');
    $this->assertSession()->pageTextContains('All settings can be overridden in your settings.php file');
    // The test and debugging controls moved off this form.
    $this->assertSession()->fieldNotExists('smtp_test_address');
    $this->assertSession()->fieldNotExists('smtp_debugging');
    $this->assertSession()->fieldExists('smtp_reroute_address');

    // The contextual help links to a help topic that has to exist. Help
    // topics are only part of the Help module from Drupal 10.2.
    if ($help_topics) {
      $this->clickLink('Overriding SMTP configuration via settings.php');
      $this->assertSession()->statusCodeEquals(200);
      $this->assertSession()->pageTextContains('What are configuration overrides?');

      foreach (['smtp.gmail', 'smtp.go_daddy'] as $topic) {
        $this->drupalGet('admin/help/topic/' . $topic);
        $this->assertSession()->statusCodeEquals(200);
      }
    }
    else {
      $this->assertSession()->linkNotExists('Overriding SMTP configuration via settings.php');
    }

    $this->drupalGet('admin/help/smtp');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->linkExists('SMTP configuration page');

    $this->drupalGet('admin/config/system/smtp');
    $this->clickLink('Advanced');
    $this->assertSession()->addressEquals('admin/config/system/smtp/advanced');
    $this->assertSession()->fieldExists('ssl__cafile');

    $this->clickLink('Test');
    $this->assertSession()->addressEquals('admin/config/system/smtp/test');
    $this->assertSession()->buttonExists('Send test e-mail');
  }

  /**
   * Tests saving the settings form in a browser.
   */
  public function testSettingsForm(): void {
    $this->drupalLogin($this->drupalCreateUser(['administer smtp module']));

    $this->drupalGet('admin/config/system/smtp');
    $this->assertSession()->pageTextContains('SMTP module is INACTIVE.');
    $this->assertSession()->elementTextContains('css', 'details#edit-onoff > summary', 'Install options');
    $this->assertSession()->fieldExists('smtp_on', $this->assertSession()->elementExists('css', 'details#edit-onoff'));
    $this->submitForm([
      'smtp_on' => 'on',
      'log_level' => (string) RfcLogLevel::DEBUG,
      'smtp_debug_level' => '3',
      'smtp_host' => 'smtp.example.com',
      'smtp_port' => '587',
      'smtp_protocol' => 'tls',
      'smtp_username' => 'mailuser',
      'smtp_password' => 'secret',
      'smtp_from' => 'from@example.com',
    ], 'Save configuration');
    $this->assertSession()->pageTextContains('The configuration options have been saved.');

    $settings = $this->readConfig('smtp.settings');
    self::assertTrue($settings->get('smtp_on'));
    self::assertSame(RfcLogLevel::DEBUG, $settings->get('log_level'));
    self::assertSame(3, $settings->get('smtp_debug_level'));
    self::assertSame('smtp.example.com', $settings->get('smtp_host'));
    self::assertSame('secret', $settings->get('smtp_password'));
    self::assertSame('SMTPMailSystem', $this->readConfig('system.mail')->get('interface.default'));

    $this->drupalGet('admin/config/system/smtp');
    $this->assertSession()->pageTextContains('SMTP module is active.');
    $this->assertSession()->pageTextContains('SMTP debugging is on');
    $this->assertSession()->fieldValueEquals('smtp_host', 'smtp.example.com');
    $this->assertSession()->fieldValueEquals('log_level', (string) RfcLogLevel::DEBUG);
    // The stored password is never sent back to the browser.
    $this->assertSession()->responseNotContains('secret');

    // Validation still guards the required values.
    $this->submitForm(['smtp_host' => '', 'smtp_from' => 'not an address'], 'Save configuration');
    $this->assertSession()->pageTextContains('You must enter an SMTP server address.');
    $this->assertSession()->pageTextContains('The provided from e-mail address is not valid.');
    self::assertSame('smtp.example.com', $this->readConfig('smtp.settings')->get('smtp_host'));
  }

  /**
   * Tests saving the advanced form in a browser.
   */
  public function testAdvancedForm(): void {
    $this->drupalLogin($this->drupalCreateUser(['administer smtp module']));

    $this->drupalGet('admin/config/system/smtp/advanced');
    // A fresh install verifies peers and has the advanced settings off.
    $this->assertSession()->checkboxNotChecked('enabled');
    $this->assertSession()->checkboxChecked('ssl__verify_peer');
    $this->assertSession()->checkboxChecked('ssl__verify_peer_name');
    $this->assertSession()->checkboxNotChecked('ssl__allow_self_signed');
    $this->assertSession()->checkboxChecked('ssl__SNI_enabled');

    $this->submitForm([
      'enabled' => TRUE,
      'ssl__cafile' => '/etc/ssl/ca.pem',
      'ssl__local_cert' => '/etc/ssl/client.pem',
    ], 'Save configuration');
    $this->assertSession()->pageTextContains('The configuration options have been saved.');

    $advanced = $this->readConfig('smtp.advanced');
    self::assertTrue($advanced->get('enabled'));
    self::assertTrue($advanced->get('ssl__verify_peer'));
    self::assertSame('/etc/ssl/ca.pem', $advanced->get('ssl__cafile'));
    self::assertSame('/etc/ssl/client.pem', $advanced->get('ssl__local_cert'));
  }

  /**
   * Tests the test form's defaults and validation.
   */
  public function testTestForm(): void {
    $account = $this->drupalCreateUser(['administer smtp module']);
    $this->drupalLogin($account);

    $this->drupalGet('admin/config/system/smtp/test');
    $this->assertSession()->fieldValueEquals('smtp_test_address', $account->getEmail());
    $this->assertSession()->fieldEnabled('smtp_test_address');

    $this->submitForm(['smtp_test_address' => 'not an address'], 'Send test e-mail');
    $this->assertSession()->pageTextContains('The provided test e-mail address, not an address, is not valid.');

    // With rerouting on, the test can only go to the reroute address.
    $this->config('smtp.settings')->set('smtp_reroute_address', 'reroute@example.com')->save();
    $this->drupalGet('admin/config/system/smtp/test');
    $this->assertSession()->fieldValueEquals('smtp_test_address', 'reroute@example.com');
    $this->assertSession()->fieldDisabled('smtp_test_address');
  }

}
