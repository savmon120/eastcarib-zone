<?php

declare(strict_types=1);

namespace Drupal\Tests\audit\Kernel;

use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the audit permissions.
 *
 * @group audit
 * @runTestsInSeparateProcesses
 */
#[Group('audit')]
#[RunTestsInSeparateProcesses]
class PermissionsKernelTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'audit',
  ];

  /**
   * Tests that every audit permission is restricted to trusted roles.
   *
   * The reports expose log messages, configuration values and security
   * findings, so both permissions carry the same warning as core's
   * "View site reports".
   */
  public function testPermissionsAreRestricted(): void {
    $permissions = \Drupal::service('user.permissions')->getPermissions();

    foreach (['view audit results', 'administer audit configuration'] as $permission) {
      $this->assertArrayHasKey($permission, $permissions);
      $this->assertTrue($permissions[$permission]['restrict access'], $permission);
    }
  }

}
