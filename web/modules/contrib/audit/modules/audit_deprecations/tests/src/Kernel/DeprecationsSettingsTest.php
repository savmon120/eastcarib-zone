<?php

declare(strict_types=1);

namespace Drupal\Tests\audit_deprecations\Kernel;

use Drupal\audit\AuditAnalyzerInterface;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the audit_deprecations.settings config and its form value handling.
 *
 * @group audit
 * @runTestsInSeparateProcesses
 */
#[Group('audit')]
#[RunTestsInSeparateProcesses]
class DeprecationsSettingsTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'audit',
    'audit_deprecations',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // Strict config schema checking validates the installed config.
    $this->installConfig(['system', 'audit', 'audit_deprecations']);
  }

  /**
   * Tests the installed config ships the default.
   */
  public function testInstalledConfigHasDefaults(): void {
    $this->assertSame('', $this->config('audit_deprecations.settings')->get('php_version'));
  }

  /**
   * Tests the PHP version value is validated before it is saved.
   *
   * @dataProvider phpVersionProvider
   */
  #[DataProvider('phpVersionProvider')]
  public function testProcessPhpVersion(mixed $value, string $expected): void {
    $analyzer = \Drupal::service('plugin.manager.audit_analyzer')->createInstance('deprecations');
    assert($analyzer instanceof AuditAnalyzerInterface);

    $this->assertSame($expected, $analyzer->processConfigurationValue('php_version', $value));
  }

  /**
   * Provides submitted values with the value that is saved.
   *
   * @return array<string, array{0: mixed, 1: string}>
   *   The cases.
   */
  public static function phpVersionProvider(): array {
    return [
      'surrounding whitespace is trimmed' => [' 8.5 ', '8.5'],
      'injection attempt' => ['8.5; rm', ''],
      'only a major' => ['8', ''],
      'two digit minor' => ['8.10', ''],
      'empty' => ['', ''],
    ];
  }

}
