<?php

declare(strict_types=1);

namespace Drupal\Tests\audit_complexity\Kernel;

use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the audit_complexity.settings defaults and their update path.
 *
 * @group audit
 * @runTestsInSeparateProcesses
 */
#[Group('audit')]
#[RunTestsInSeparateProcesses]
class ComplexitySettingsTest extends KernelTestBase {

  /**
   * Settings added by audit_complexity_update_10001() with their defaults.
   *
   * These are the historical values; audit_complexity_update_10002() moves the
   * maintainability index thresholds to the current defaults.
   */
  protected const ADDED_DEFAULTS = [
    'mi_warning_threshold' => 65,
    'mi_error_threshold' => 40,
    'detect_magic_render_keys' => TRUE,
    'detect_global_variables' => TRUE,
    'detect_error_suppression' => TRUE,
  ];

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'audit',
    'audit_complexity',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // Strict config schema checking validates the installed config.
    $this->installConfig(['system', 'audit', 'audit_complexity']);
  }

  /**
   * Tests that the installed config ships every setting with its default.
   */
  public function testInstalledConfigHasDefaults(): void {
    $config = $this->config('audit_complexity.settings');
    $expected = [
      'mi_warning_threshold' => 40,
      'mi_error_threshold' => 20,
    ] + self::ADDED_DEFAULTS;
    foreach ($expected as $key => $default) {
      $this->assertSame($default, $config->get($key), $key);
    }
    $this->assertNull($config->get('include_tests'));
  }

  /**
   * Tests the update hook removes the stale include_tests setting.
   */
  public function testUpdateRemovesIncludeTests(): void {
    // Strict schema rejects the key through Config::set(), so seed the stale
    // value directly in the storage, as an older site would have it.
    $storage = \Drupal::service('config.storage');
    $storage->write('audit_complexity.settings', ['include_tests' => TRUE] + $storage->read('audit_complexity.settings'));
    \Drupal::configFactory()->reset('audit_complexity.settings');

    \Drupal::moduleHandler()->loadInclude('audit_complexity', 'install');
    $message = audit_complexity_update_10003();

    $this->assertStringContainsString('include_tests', $message);
    $this->assertNull($this->config('audit_complexity.settings')->get('include_tests'));
    $this->assertSame(10, $this->config('audit_complexity.settings')->get('ccn_warning_threshold'));
  }

  /**
   * Tests the include_tests update hook is idempotent.
   */
  public function testUpdateRemovesIncludeTestsIsIdempotent(): void {
    \Drupal::moduleHandler()->loadInclude('audit_complexity', 'install');
    $message = audit_complexity_update_10003();

    $this->assertStringContainsString('No include_tests', $message);
  }

  /**
   * Tests the include_tests update hook is a no-op without the config.
   */
  public function testUpdateRemovesIncludeTestsWithoutConfig(): void {
    $this->config('audit_complexity.settings')->delete();

    \Drupal::moduleHandler()->loadInclude('audit_complexity', 'install');
    audit_complexity_update_10003();

    $this->assertTrue(\Drupal::configFactory()->get('audit_complexity.settings')->isNew());
  }

  /**
   * Tests the update hook adds missing defaults and keeps existing values.
   */
  public function testUpdateAddsMissingDefaults(): void {
    $config = $this->config('audit_complexity.settings');
    foreach (array_keys(self::ADDED_DEFAULTS) as $key) {
      $config->clear($key);
    }
    $config->set('mi_error_threshold', 30)
      ->set('detect_global_variables', FALSE)
      ->save();

    \Drupal::moduleHandler()->loadInclude('audit_complexity', 'install');
    $message = audit_complexity_update_10001();
    $this->assertNotSame('', $message);

    $expected = [
      'mi_error_threshold' => 30,
      'detect_global_variables' => FALSE,
    ] + self::ADDED_DEFAULTS;
    $config = $this->config('audit_complexity.settings');
    foreach ($expected as $key => $value) {
      $this->assertSame($value, $config->get($key), $key);
    }
    // Pre-existing settings are untouched.
    $this->assertSame(10, $config->get('ccn_warning_threshold'));
  }

  /**
   * Tests update 10002 moves only the old default MI thresholds.
   *
   * @param array{0: int, 1: int} $before
   *   The warning and error thresholds before the update.
   * @param array{0: int, 1: int} $after
   *   The expected warning and error thresholds after the update.
   *
   * @dataProvider miThresholdProvider
   */
  #[DataProvider('miThresholdProvider')]
  public function testUpdateMovesOldMiDefaults(array $before, array $after): void {
    $this->config('audit_complexity.settings')
      ->set('mi_warning_threshold', $before[0])
      ->set('mi_error_threshold', $before[1])
      ->save();

    \Drupal::moduleHandler()->loadInclude('audit_complexity', 'install');
    $this->assertNotSame('', audit_complexity_update_10002());

    $config = $this->config('audit_complexity.settings');
    $this->assertSame($after[0], $config->get('mi_warning_threshold'));
    $this->assertSame($after[1], $config->get('mi_error_threshold'));
  }

  /**
   * Provides threshold pairs before and after update 10002.
   *
   * @return array<string, array{0: array{0: int, 1: int}, 1: array{0: int, 1: int}}>
   *   The test cases.
   */
  public static function miThresholdProvider(): array {
    return [
      'old defaults are moved' => [[65, 40], [40, 20]],
      'custom values are kept' => [[70, 30], [70, 30]],
      'only the warning is old' => [[65, 30], [40, 30]],
      'only the error is old' => [[50, 40], [50, 20]],
      'already new defaults' => [[40, 20], [40, 20]],
    ];
  }

  /**
   * Tests the update hook is a no-op when the config does not exist.
   */
  public function testUpdateWithoutConfig(): void {
    $this->config('audit_complexity.settings')->delete();

    \Drupal::moduleHandler()->loadInclude('audit_complexity', 'install');
    audit_complexity_update_10001();
    audit_complexity_update_10002();

    $this->assertTrue(\Drupal::configFactory()->get('audit_complexity.settings')->isNew());
  }

}
