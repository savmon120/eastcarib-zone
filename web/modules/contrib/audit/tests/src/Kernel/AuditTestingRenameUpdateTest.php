<?php

declare(strict_types=1);

namespace Drupal\Tests\audit\Kernel;

use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests audit_update_10010(), the audit_phpunit to audit_testing migration.
 *
 * @group audit
 * @runTestsInSeparateProcesses
 */
#[Group('audit')]
#[RunTestsInSeparateProcesses]
class AuditTestingRenameUpdateTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'audit'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['system', 'audit']);
    $this->installSchema('user', ['users_data']);
    \Drupal::moduleHandler()->loadInclude('audit', 'install');
  }

  /**
   * Seeds the legacy phpunit data of an old site.
   *
   * @param bool $install_module
   *   Whether audit_phpunit is installed.
   */
  protected function seedLegacy(bool $install_module): void {
    if ($install_module) {
      $this->enableModules(['audit_phpunit']);
      \Drupal::configFactory()->getEditable('audit_phpunit.settings')
        ->set('exclude_modules', "foo\nbar")
        ->save();
    }
    \Drupal::configFactory()->getEditable('audit.settings')
      ->set('multipliers.phpunit', 5)
      ->save();
    \Drupal::state()->setMultiple([
      'audit.score.phpunit' => ['timestamp' => 100, 'total_score' => 80, 'factors' => []],
      'audit.scores.index' => ['phpunit' => 100],
    ]);
  }

  /**
   * Tests that an installed audit_phpunit is replaced with its data intact.
   */
  public function testMigratesInstalledModule(): void {
    $this->seedLegacy(TRUE);

    audit_update_10010();

    $this->assertMigrated();
  }

  /**
   * Asserts the end state of a full migration from scenario 1.
   */
  protected function assertMigrated(): void {
    \Drupal::configFactory()->reset();
    $modules = \Drupal::configFactory()->get('core.extension')->get('module');
    $this->assertArrayHasKey('audit_testing', $modules);
    $this->assertArrayNotHasKey('audit_phpunit', $modules);
    $this->assertSame("foo\nbar", \Drupal::configFactory()->get('audit_testing.settings')->get('exclude_modules'));
    $this->assertTrue(\Drupal::configFactory()->get('audit_phpunit.settings')->isNew());
    $audit = \Drupal::configFactory()->get('audit.settings');
    $this->assertSame(5, $audit->get('multipliers.testing'));
    $this->assertNull($audit->get('multipliers.phpunit'));
    $state = \Drupal::state();
    $state->resetCache();
    $this->assertSame(['timestamp' => 100, 'total_score' => 80, 'factors' => []], $state->get('audit.score.testing'));
    $this->assertNull($state->get('audit.score.phpunit'));
    $this->assertSame(['testing' => 100], $state->get('audit.scores.index'));
    $definitions = \Drupal::service('plugin.manager.audit_analyzer')->getDefinitions();
    $this->assertArrayHasKey('testing', $definitions);
    $this->assertArrayNotHasKey('phpunit', $definitions);
  }

  /**
   * Tests that orphaned phpunit data is cleaned when audit_testing is absent.
   */
  public function testCleansOrphansWhenNotInstalled(): void {
    $this->seedLegacy(FALSE);

    audit_update_10010();

    \Drupal::configFactory()->reset();
    $modules = \Drupal::configFactory()->get('core.extension')->get('module');
    $this->assertArrayNotHasKey('audit_testing', $modules);
    $audit = \Drupal::configFactory()->get('audit.settings');
    $this->assertNull($audit->get('multipliers.phpunit'));
    $this->assertNull($audit->get('multipliers.testing'));
    $state = \Drupal::state();
    $state->resetCache();
    $this->assertNull($state->get('audit.score.phpunit'));
    $this->assertNull($state->get('audit.score.testing'));
    $this->assertSame([], $state->get('audit.scores.index'));
  }

  /**
   * Tests that a clean site is left alone.
   */
  public function testNothingToMigrate(): void {
    $message = audit_update_10010();

    $this->assertStringContainsString('nothing to migrate', $message);
    \Drupal::configFactory()->reset();
    $modules = \Drupal::configFactory()->get('core.extension')->get('module');
    $this->assertArrayNotHasKey('audit_testing', $modules);
  }

  /**
   * Tests that running the hook twice changes nothing the second time.
   */
  public function testIsIdempotent(): void {
    $this->seedLegacy(TRUE);

    audit_update_10010();
    $message = audit_update_10010();

    $this->assertStringContainsString('nothing to migrate', $message);
    $this->assertMigrated();
  }

  /**
   * Tests that existing audit_testing data is never overwritten.
   */
  public function testKeepsExistingAuditTestingData(): void {
    \Drupal::service('module_installer')->install(['audit_testing']);
    \Drupal::configFactory()->getEditable('audit_testing.settings')
      ->set('exclude_modules', 'keep_me')
      ->save();
    \Drupal::configFactory()->getEditable('audit.settings')
      ->set('multipliers.testing', 2)
      ->save();
    \Drupal::state()->set('audit.score.testing', ['total_score' => 10]);

    $this->enableModules(['audit_phpunit']);
    \Drupal::configFactory()->getEditable('audit_phpunit.settings')
      ->set('exclude_modules', 'foo')
      ->save();
    \Drupal::configFactory()->getEditable('audit.settings')
      ->set('multipliers.phpunit', 5)
      ->save();
    \Drupal::state()->set('audit.score.phpunit', ['total_score' => 80]);

    audit_update_10010();

    \Drupal::configFactory()->reset();
    $modules = \Drupal::configFactory()->get('core.extension')->get('module');
    $this->assertArrayNotHasKey('audit_phpunit', $modules);
    $this->assertSame('keep_me', \Drupal::configFactory()->get('audit_testing.settings')->get('exclude_modules'));
    $audit = \Drupal::configFactory()->get('audit.settings');
    $this->assertSame(2, $audit->get('multipliers.testing'));
    $this->assertNull($audit->get('multipliers.phpunit'));
    $state = \Drupal::state();
    $state->resetCache();
    $this->assertSame(['total_score' => 10], $state->get('audit.score.testing'));
    $this->assertNull($state->get('audit.score.phpunit'));
  }

}
