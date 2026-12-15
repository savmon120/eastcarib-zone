<?php

declare(strict_types=1);

namespace Drupal\Tests\audit\Kernel;

use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests audit_update_10009() and the shipped not_needed_modules default.
 *
 * @group audit
 * @runTestsInSeparateProcesses
 */
#[Group('audit')]
#[RunTestsInSeparateProcesses]
class AuditSettingsUpdateTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'audit',
    'audit_modules',
    'audit_performance',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['system', 'audit', 'audit_modules', 'audit_performance']);
    \Drupal::moduleHandler()->loadInclude('audit', 'install');
  }

  /**
   * Writes legacy keys straight to the storage, bypassing the schema.
   *
   * The legacy keys are no longer part of the schema or the install config,
   * so they can only be seeded through the raw storage, as an old site would
   * have them.
   *
   * @param string $name
   *   The config object name.
   * @param array<string, mixed> $values
   *   The values to merge into the stored data.
   */
  protected function seed(string $name, array $values): void {
    $storage = \Drupal::service('config.storage');
    $storage->write($name, $values + (array) $storage->read($name));
    \Drupal::configFactory()->reset($name);
  }

  /**
   * Reads a value from the config, bypassing the config factory cache.
   *
   * @param string $name
   *   The config object name.
   * @param string $key
   *   The key.
   *
   * @return mixed
   *   The stored value.
   */
  protected function stored(string $name, string $key): mixed {
    \Drupal::configFactory()->reset($name);
    return \Drupal::configFactory()->get($name)->get($key);
  }

  /**
   * Tests that both legacy keys are merged into the global list.
   */
  public function testMigratesBothLegacyKeys(): void {
    $this->seed('audit_performance.settings', ['ignore_bigpipe_sessionless' => TRUE]);
    $this->seed('audit_modules.settings', ['ignored_recommendations' => "responsive_image\nredirect\nbig_pipe_sessionless"]);

    $message = audit_update_10009();

    $this->assertSame("big_pipe_sessionless\nresponsive_image\nredirect", $this->stored('audit.settings', 'not_needed_modules'));
    $this->assertNull($this->stored('audit_performance.settings', 'ignore_bigpipe_sessionless'));
    $this->assertNull($this->stored('audit_modules.settings', 'ignored_recommendations'));
    $this->assertStringContainsString('big_pipe_sessionless', $message);
    $this->assertStringNotContainsString('already in place', $message);
  }

  /**
   * Tests that a FALSE checkbox and an empty list leave the list empty.
   */
  public function testCheckboxFalseAndEmptyList(): void {
    $this->seed('audit_performance.settings', ['ignore_bigpipe_sessionless' => FALSE]);
    $this->seed('audit_modules.settings', ['ignored_recommendations' => '']);

    $message = audit_update_10009();

    $this->assertSame('', $this->stored('audit.settings', 'not_needed_modules'));
    $this->assertNull($this->stored('audit_performance.settings', 'ignore_bigpipe_sessionless'));
    $this->assertNull($this->stored('audit_modules.settings', 'ignored_recommendations'));
    $this->assertStringContainsString('removed', $message);
    $this->assertStringNotContainsString('already in place', $message);
  }

  /**
   * Tests that running the hook twice changes nothing the second time.
   */
  public function testIsIdempotent(): void {
    $this->seed('audit_performance.settings', ['ignore_bigpipe_sessionless' => TRUE]);
    $this->seed('audit_modules.settings', ['ignored_recommendations' => "redirect"]);

    audit_update_10009();
    $first = $this->stored('audit.settings', 'not_needed_modules');
    $this->assertSame("big_pipe_sessionless\nredirect", $first);

    $message = audit_update_10009();

    $this->assertStringContainsString('already in place', $message);
    $this->assertSame($first, $this->stored('audit.settings', 'not_needed_modules'));
  }

  /**
   * Tests that missing submodule configuration does not break the hook.
   */
  public function testWithoutSubmoduleConfig(): void {
    $this->config('audit_performance.settings')->delete();
    $this->config('audit_modules.settings')->delete();
    \Drupal::configFactory()->reset();

    $message = audit_update_10009();

    $this->assertStringContainsString('already in place', $message);
    $this->assertSame('', $this->stored('audit.settings', 'not_needed_modules'));
    $this->assertTrue($this->config('audit_performance.settings')->isNew());
    $this->assertTrue($this->config('audit_modules.settings')->isNew());
  }

  /**
   * Tests the installed configuration for new sites.
   */
  public function testInstalledConfigHasDefault(): void {
    $this->assertSame('', $this->stored('audit.settings', 'not_needed_modules'));
    $this->assertNull($this->stored('audit_performance.settings', 'ignore_bigpipe_sessionless'));
    $this->assertNull($this->stored('audit_modules.settings', 'ignored_recommendations'));
  }

}
