<?php

declare(strict_types=1);

namespace Drupal\Tests\audit_health_check\Kernel;

use Drupal\audit_health_check\Hook\AuditHealthCheckHooks;
use Drupal\Core\Form\FormState;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Pins the health check section added to the audit settings form.
 *
 * @group audit
 * @runTestsInSeparateProcesses
 */
#[Group('audit')]
#[RunTestsInSeparateProcesses]
class HealthCheckSettingsFormAlterTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'audit',
    'audit_config_checks',
    'audit_health_check',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['audit_health_check']);
  }

  /**
   * Builds the section the way the settings form alter does.
   *
   * @return array<string, mixed>
   *   The whole altered form.
   */
  private function alter(): array {
    $form = [];
    $form_state = new FormState();
    $form_id = 'audit_settings';
    \Drupal::moduleHandler()->alter('form_audit_settings', $form, $form_state, $form_id);
    return $form;
  }

  /**
   * Submits the health check values through the submit handler of the alter.
   *
   * @param array<string, mixed> $values
   *   The values of the audit_health_check form section.
   */
  private function submit(array $values): void {
    $callable = $this->alter()['#submit'][0];
    $form = [];
    $form_state = new FormState();
    $form_state->setValue('audit_health_check', $values);
    $callable($form, $form_state);
  }

  /**
   * Returns the health check configuration as persisted in the storage.
   *
   * Read from the storage, not the config factory: the factory caches editable
   * objects, so an unsaved change would still be visible through it.
   *
   * @return array<string, mixed>
   *   The raw stored data.
   */
  private function stored(): array {
    return \Drupal::service('config.storage')->read('audit_health_check.settings') ?: [];
  }

  /**
   * Tests the section with stored configuration only.
   */
  public function testSectionWithStoredConfig(): void {
    $this->config('audit_health_check.settings')
      ->set('secret', 'abcdefghijklmnop')
      ->set('min_scores', ['config_checks' => 80])
      ->set('cron_max_age', 0)
      ->set('check_files', FALSE)
      ->save();

    $form = $this->alter();
    $section = $form['audit_health_check'];

    $this->assertSame([[AuditHealthCheckHooks::class, 'settingsSubmit']], $form['#submit']);
    $this->assertSame('details', $section['#type']);
    $this->assertSame('Health check endpoint', (string) $section['#title']);
    $this->assertTrue($section['#open']);
    $this->assertTrue($section['#tree']);
    $this->assertSame(-79, $section['#weight']);
    $this->assertSame([
      '#type', '#title', '#open', '#tree', '#weight', 'info', 'url', 'secret',
      'config_checks', 'check_database', 'cron_max_age', 'check_files',
      'check_cache', 'show_time', 'show_details',
    ], array_keys($section));

    $this->assertStringStartsWith('<code>http', (string) $section['url']['#markup']);
    $this->assertStringContainsString('/audit/health?secret=abcdefghijklmnop</code>', (string) $section['url']['#markup']);
    $this->assertSame('textfield', $section['secret']['#type']);
    $this->assertSame('abcdefghijklmnop', $section['secret']['#default_value']);
    $this->assertTrue($section['secret']['#required']);
    $this->assertSame([[AuditHealthCheckHooks::class, 'validateSecret']], $section['secret']['#element_validate']);
    $this->assertSame(80, $section['config_checks']['#default_value']);
    $this->assertTrue($section['check_database']['#default_value']);
    $this->assertNull($section['cron_max_age']['#default_value']);
    $this->assertFalse($section['check_files']['#default_value']);
    $this->assertArrayNotHasKey('#disabled', $section['check_files']);
    $this->assertArrayNotHasKey('#disabled', $section['show_details']);
  }

  /**
   * Tests that settings.php overrides are shown and not editable.
   */
  public function testSectionWithSettingsOverrides(): void {
    $GLOBALS['config']['audit_health_check.settings']['secret'] = 'override-secret-0123456789';
    $GLOBALS['config']['audit_health_check.settings']['check_cache'] = FALSE;
    \Drupal::service('config.factory')->reset('audit_health_check.settings');

    $section = $this->alter()['audit_health_check'];

    $this->assertSame([
      '#type' => 'item',
      '#title' => 'Secret',
      '#markup' => '<em>The secret is defined in <code>settings.php</code> and cannot be modified from this form.</em>',
    ], array_map(fn ($value) => $value instanceof \Stringable ? (string) $value : $value, $section['secret']));
    $this->assertStringContainsString('secret=override-secret-0123456789', (string) $section['url']['#markup']);

    $this->assertTrue($section['check_cache']['#disabled']);
    $this->assertSame(
      'This setting is defined in <code>settings.php</code> and cannot be modified from this form.',
      (string) $section['check_cache']['#description']
    );
    $this->assertSame('checkbox', $section['check_cache']['#type']);
    $this->assertArrayNotHasKey('#disabled', $section['check_files']);
  }

  /**
   * Tests the secret validation callback.
   */
  public function testSecretValidation(): void {
    $callable = $this->alter()['audit_health_check']['secret']['#element_validate'][0];

    $form_state = new FormState();
    $element = ['#value' => 'short', '#parents' => ['audit_health_check', 'secret']];
    $callable($element, $form_state);
    $errors = $form_state->getErrors();
    $this->assertCount(1, $errors);
    $this->assertSame('The secret must be at least 16 letters, digits, hyphens or underscores.', (string) reset($errors));

    foreach (['abcdefghijklmn_-', ''] as $value) {
      $form_state = new FormState();
      $element = ['#value' => $value, '#parents' => ['audit_health_check', 'secret']];
      $callable($element, $form_state);
      $this->assertSame([], $form_state->getErrors(), "value '$value'");
    }
  }

  /**
   * Tests the submit handler stores normalized values.
   */
  public function testSubmitSavesNormalizedValues(): void {
    $this->submit([
      'secret' => ' abcdefghijklmnopq ',
      'config_checks' => '150',
      'check_database' => 1,
      'cron_max_age' => '-3',
      'check_files' => 0,
      'check_cache' => 1,
      'show_time' => 1,
      'show_details' => 0,
    ]);

    $stored = $this->stored();
    $this->assertSame('abcdefghijklmnopq', $stored['secret']);
    $this->assertSame(['config_checks' => 100], $stored['min_scores']);
    $this->assertSame(0, $stored['cron_max_age']);
    $this->assertTrue($stored['check_database']);
    $this->assertFalse($stored['check_files']);
    $this->assertTrue($stored['check_cache']);
    $this->assertTrue($stored['show_time']);
    $this->assertFalse($stored['show_details']);

    $this->submit(['secret' => 'abcdefghijklmnopq', 'config_checks' => '']);
    $this->assertSame([], $this->stored()['min_scores']);
  }

  /**
   * Tests keys overridden in settings.php keep their stored value on submit.
   */
  public function testSubmitKeepsOverriddenKeys(): void {
    $this->config('audit_health_check.settings')
      ->set('secret', 'stored-secret-0123456789')
      ->save();
    $GLOBALS['config']['audit_health_check.settings']['secret'] = 'override-secret-0123456789';
    \Drupal::service('config.factory')->reset('audit_health_check.settings');

    $this->submit(['secret' => 'form-secret-0123456789']);

    $this->assertSame('stored-secret-0123456789', $this->stored()['secret']);
  }

  /**
   * Tests the callables stored in the form survive serialization.
   */
  public function testCallablesSurviveSerialization(): void {
    $form = $this->alter();

    $restored = unserialize(serialize($form['#submit']), ['allowed_classes' => FALSE]);
    $this->assertSame($form['#submit'], $restored);
  }

}
