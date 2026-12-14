<?php

declare(strict_types=1);

namespace Drupal\Tests\smtp\Kernel\Form;

use Drupal\Core\Form\FormState;
use Drupal\Core\Logger\RfcLogLevel;
use Drupal\KernelTests\KernelTestBase;
use Drupal\smtp\Form\AdvancedForm;
use Drupal\smtp\Form\SMTPConfigForm;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the settings forms against real configuration and overrides.
 *
 * Strict config schema checking is on, so every submission below also proves
 * that what the forms save matches the schema.
 *
 * @group smtp
 */
#[Group('smtp')]
#[RunTestsInSeparateProcesses]
final class SMTPConfigFormKernelTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['smtp', 'system', 'user'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['system', 'smtp']);
  }

  /**
   * Returns submittable values for the settings form.
   *
   * @param array $overrides
   *   Values to override.
   *
   * @return array
   *   The form values.
   */
  protected function getValues(array $overrides = []): array {
    return $overrides + [
      'smtp_on' => 'off',
      'log_level' => (string) RfcLogLevel::ERROR,
      'smtp_debug_level' => '2',
      'smtp_host' => 'smtp.example.com',
      'smtp_hostbackup' => '',
      'smtp_port' => '587',
      'smtp_protocol' => 'tls',
      'smtp_autotls' => 'on',
      'smtp_timeout' => '30',
      'smtp_username' => 'mailuser',
      'smtp_password' => 'secret',
      'smtp_from' => 'from@example.com',
      'smtp_fromname' => 'From name',
      'smtp_reroute_address' => '',
      // Programmatic submissions uncheck a checkbox with NULL, not 0.
      'smtp_allowhtml' => NULL,
      'smtp_client_hostname' => '',
      'smtp_client_helo' => '',
      'smtp_keepalive' => NULL,
    ];
  }

  /**
   * Submits the settings form.
   *
   * @param array $values
   *   The values to submit.
   *
   * @return \Drupal\Core\Form\FormState
   *   The form state after submission.
   */
  protected function submitSettings(array $values): FormState {
    $form_state = (new FormState())->setValues($values);
    $this->container->get('form_builder')->submitForm(SMTPConfigForm::class, $form_state);
    $this->container->get('config.factory')->clearStaticCache();
    return $form_state;
  }

  /**
   * Tests that a submission stores correctly typed values.
   */
  public function testSubmitStoresTypedValues(): void {
    $form_state = $this->submitSettings($this->getValues([
      'log_level' => (string) RfcLogLevel::DEBUG,
      'smtp_debug_level' => '3',
      'smtp_allowhtml' => 1,
      'smtp_keepalive' => 1,
    ]));
    self::assertSame([], $form_state->getErrors());

    $settings = $this->config('smtp.settings');
    // The mail system compares log_level strictly with RfcLogLevel::DEBUG, so
    // the select's string value has to be stored as an integer.
    self::assertSame(RfcLogLevel::DEBUG, $settings->get('log_level'));
    self::assertSame(3, $settings->get('smtp_debug_level'));
    self::assertSame(30, $settings->get('smtp_timeout'));
    self::assertSame('587', $settings->get('smtp_port'));
    self::assertTrue($settings->get('smtp_autotls'));
    self::assertTrue($settings->get('smtp_allowhtml'));
    self::assertTrue($settings->get('smtp_keepalive'));
    self::assertFalse($settings->get('smtp_on'));
    self::assertSame('smtp.example.com', $settings->get('smtp_host'));
    self::assertSame('secret', $settings->get('smtp_password'));

    // Keys that were removed after 8.x-1.4 are not written back.
    $raw = $settings->getRawData();
    self::assertArrayNotHasKey('smtp_test_address', $raw);
    self::assertArrayNotHasKey('smtp_debugging', $raw);
    self::assertArrayNotHasKey('smtp_queue', $raw);
  }

  /**
   * Tests that an empty password keeps the stored one.
   */
  public function testEmptyPasswordKeepsStoredPassword(): void {
    $this->submitSettings($this->getValues());
    $this->submitSettings($this->getValues(['smtp_password' => '', 'smtp_host' => 'other.example.com']));

    $settings = $this->config('smtp.settings');
    self::assertSame('other.example.com', $settings->get('smtp_host'));
    self::assertSame('secret', $settings->get('smtp_password'));
  }

  /**
   * Tests that the previous mail system is remembered and restored.
   */
  public function testPreviousMailSystemIsRestored(): void {
    $this->config('system.mail')->set('interface.default', 'test_mail_collector')->save();

    $this->submitSettings($this->getValues(['smtp_on' => 'on']));
    self::assertTrue($this->config('smtp.settings')->get('smtp_on'));
    self::assertSame('test_mail_collector', $this->config('smtp.settings')->get('prev_mail_system'));
    self::assertSame('SMTPMailSystem', $this->config('system.mail')->get('interface.default'));

    // Saving again while on must not replace the remembered mail system with
    // SMTPMailSystem itself.
    $this->submitSettings($this->getValues(['smtp_on' => 'on', 'smtp_fromname' => 'Changed']));
    self::assertSame('test_mail_collector', $this->config('smtp.settings')->get('prev_mail_system'));

    $this->submitSettings($this->getValues(['smtp_on' => 'off']));
    self::assertFalse($this->config('smtp.settings')->get('smtp_on'));
    self::assertSame('test_mail_collector', $this->config('system.mail')->get('interface.default'));
  }

  /**
   * Tests that settings.php overrides are shown, locked and never saved.
   */
  public function testOverriddenValuesAreShownButNotSaved(): void {
    $this->submitSettings($this->getValues());

    $GLOBALS['config']['smtp.settings']['smtp_host'] = 'override.example.com';
    $GLOBALS['config']['smtp.settings']['smtp_password'] = 'override-secret';
    $GLOBALS['config']['smtp.settings']['smtp_on'] = TRUE;
    $GLOBALS['config']['smtp.settings']['log_level'] = RfcLogLevel::DEBUG;
    $this->container->get('config.factory')->clearStaticCache();

    $form = $this->container->get('form_builder')->getForm(SMTPConfigForm::class);

    // Overridden elements show the effective value and are locked.
    self::assertSame('override.example.com', $form['server']['smtp_host']['#default_value']);
    self::assertTrue($form['server']['smtp_host']['#disabled']);
    self::assertStringStartsWith('(Overridden)', (string) $form['server']['smtp_host']['#description']);
    self::assertTrue($form['auth']['smtp_password']['#disabled']);
    self::assertSame('on', $form['onoff']['smtp_on']['#default_value']);
    self::assertTrue($form['onoff']['smtp_on']['#disabled']);

    self::assertSame(RfcLogLevel::DEBUG, $form['log_level']['#default_value']);
    self::assertTrue($form['log_level']['#disabled']);
    self::assertStringStartsWith('(Overridden)', (string) $form['log_level']['#description']);

    // The on/off switch sits in its own fieldset, as it did in 8.x-1.4.
    self::assertSame('details', $form['onoff']['#type']);
    self::assertSame('Install options', (string) $form['onoff']['#title']);
    self::assertSame('form', $form['#type']);
    self::assertArrayNotHasKey('#title', $form);

    // Everything else stays editable.
    self::assertSame('587', $form['server']['smtp_port']['#default_value']);
    self::assertFalse($form['server']['smtp_port']['#disabled']);
    self::assertStringStartsNotWith('(Overridden)', (string) $form['server']['smtp_port']['#description']);

    // The overridden password must never be printed into the page.
    $html = (string) $this->container->get('renderer')->renderRoot($form);
    self::assertStringNotContainsString('override-secret', $html);

    // Saving writes the editable values and leaves the overridden ones alone.
    $this->submitSettings($this->getValues(['smtp_port' => '2525']));

    $raw = $this->container->get('config.factory')->getEditable('smtp.settings')->getRawData();
    self::assertSame('2525', $raw['smtp_port']);
    self::assertSame('smtp.example.com', $raw['smtp_host']);
    self::assertSame('secret', $raw['smtp_password']);
    self::assertFalse($raw['smtp_on']);
    self::assertSame(RfcLogLevel::ERROR, $raw['log_level']);
  }

  /**
   * Tests that the advanced form stores correctly typed values.
   */
  public function testAdvancedFormSubmit(): void {
    $form_state = (new FormState())->setValues([
      'enabled' => 1,
      'socket__bindto' => '192.0.2.10:0',
      'ssl__peer_name' => 'mail.example.com',
      'ssl__verify_peer' => 1,
      // Programmatic submissions uncheck a checkbox with NULL, not 0.
      'ssl__verify_peer_name' => NULL,
      'ssl__allow_self_signed' => 1,
      'ssl__cafile' => '/etc/ssl/ca.pem',
      'ssl__capath' => '',
      'ssl__local_cert' => '/etc/ssl/client.pem',
      'ssl__local_pk' => '/etc/ssl/client.key',
      'ssl__passphrase' => 'passphrase',
      'ssl__verify_depth' => '3',
      'ssl__SNI_enabled' => 1,
    ]);
    $this->container->get('form_builder')->submitForm(AdvancedForm::class, $form_state);
    self::assertSame([], $form_state->getErrors());
    $this->container->get('config.factory')->clearStaticCache();

    $advanced = $this->config('smtp.advanced');
    self::assertTrue($advanced->get('enabled'));
    self::assertTrue($advanced->get('ssl__verify_peer'));
    self::assertFalse($advanced->get('ssl__verify_peer_name'));
    self::assertTrue($advanced->get('ssl__allow_self_signed'));
    self::assertTrue($advanced->get('ssl__SNI_enabled'));
    self::assertSame('/etc/ssl/ca.pem', $advanced->get('ssl__cafile'));
    self::assertSame('192.0.2.10:0', $advanced->get('socket__bindto'));
    self::assertSame('3', $advanced->get('ssl__verify_depth'));
  }

  /**
   * Tests that overridden advanced settings are locked in the form.
   */
  public function testAdvancedFormOverrides(): void {
    $GLOBALS['config']['smtp.advanced']['ssl__cafile'] = '/override/ca.pem';
    $GLOBALS['config']['smtp.advanced']['enabled'] = TRUE;
    $this->container->get('config.factory')->clearStaticCache();

    $form = $this->container->get('form_builder')->getForm(AdvancedForm::class);

    self::assertTrue($form['enabled']['#disabled']);
    self::assertTrue($form['enabled']['#default_value']);
    self::assertSame('/override/ca.pem', $form['ssl']['ssl__cafile']['#default_value']);
    self::assertTrue($form['ssl']['ssl__cafile']['#disabled']);
    self::assertFalse($form['ssl']['ssl__capath']['#disabled']);
  }

  /**
   * Tests that the advanced form never saves a settings.php override.
   */
  public function testAdvancedFormDoesNotSaveOverrides(): void {
    $GLOBALS['config']['smtp.advanced']['ssl__passphrase'] = 'override-passphrase';
    $GLOBALS['config']['smtp.advanced']['enabled'] = TRUE;
    $this->container->get('config.factory')->clearStaticCache();

    // A browser does not send locked elements, so the form falls back to
    // their default value, which is the overridden one.
    $form_state = (new FormState())->setValues([
      'ssl__verify_peer' => 1,
      'ssl__verify_peer_name' => 1,
      'ssl__SNI_enabled' => 1,
      'ssl__cafile' => '/etc/ssl/ca.pem',
    ]);
    $this->container->get('form_builder')->submitForm(AdvancedForm::class, $form_state);
    self::assertSame('override-passphrase', $form_state->getValue('ssl__passphrase'));

    $raw = $this->container->get('config.factory')->getEditable('smtp.advanced')->getRawData();
    self::assertSame('', $raw['ssl__passphrase']);
    self::assertFalse($raw['enabled']);
    self::assertSame('/etc/ssl/ca.pem', $raw['ssl__cafile']);
  }

}
