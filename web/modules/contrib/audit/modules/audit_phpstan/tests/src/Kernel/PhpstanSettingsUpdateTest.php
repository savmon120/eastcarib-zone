<?php

declare(strict_types=1);

namespace Drupal\Tests\audit_phpstan\Kernel;

use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests audit_phpstan_update_10001() and the shipped default settings.
 *
 * @group audit
 * @runTestsInSeparateProcesses
 */
#[Group('audit')]
#[RunTestsInSeparateProcesses]
class PhpstanSettingsUpdateTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'audit',
    'audit_phpstan',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['system', 'audit', 'audit_phpstan']);
    \Drupal::moduleHandler()->loadInclude('audit_phpstan', 'install');
  }

  /**
   * Reads the stored data, bypassing the config factory cache.
   *
   * @return array<string, mixed>
   *   The raw stored settings.
   */
  protected function stored(): array {
    return (array) \Drupal::service('config.storage')->read('audit_phpstan.settings');
  }

  /**
   * Writes the legacy key straight to the storage, bypassing the schema.
   *
   * The key is no longer part of the schema or the install config, so it can
   * only be seeded through the raw storage, as an old site would have it.
   */
  protected function seedLegacyKey(): void {
    $storage = \Drupal::service('config.storage');
    $storage->write('audit_phpstan.settings', $this->stored() + ['skip_deprecations' => TRUE]);
    \Drupal::configFactory()->reset('audit_phpstan.settings');
  }

  /**
   * Tests that the update removes the key and leaves the others alone.
   */
  public function testUpdateRemovesSkipDeprecations(): void {
    $this->seedLegacyKey();
    $before = $this->stored();
    $this->assertArrayHasKey('skip_deprecations', $before);
    $expected = $before;
    unset($expected['skip_deprecations']);

    $message = audit_phpstan_update_10001();

    $this->assertSame($expected, $this->stored());
    $this->assertStringContainsString('audit_deprecations', $message);
    $this->assertStringNotContainsString('No skip_deprecations', $message);
  }

  /**
   * Tests that a second run changes nothing and says so.
   */
  public function testUpdateIsIdempotent(): void {
    $this->seedLegacyKey();
    audit_phpstan_update_10001();
    $after_first = $this->stored();

    $message = audit_phpstan_update_10001();

    $this->assertSame($after_first, $this->stored());
    $this->assertSame('No skip_deprecations setting to remove from audit_phpstan.settings.', $message);
  }

  /**
   * Tests that a fresh install no longer ships the key.
   */
  public function testFreshInstallHasNoSkipDeprecations(): void {
    $stored = $this->stored();

    $this->assertArrayNotHasKey('skip_deprecations', $stored);
    $this->assertArrayHasKey('skip_phpdoc_types', $stored);
  }

}
